<?php

namespace App\Services;

use App\Enums\IssueStatus;
use App\Models\Assignment;
use App\Models\AssignmentDelay;
use App\Models\IssueInspection;
use App\Models\Technician;
use App\Models\TicketIssue;
use App\Models\Trip;
use App\Models\TripStopIssue;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Bookings -- "schedules" in the contract (docs/MAINTENANCE.md §2): a
 * technician, a day (and optional hour), `kind` work or inspection, and the
 * trip that carries it.
 *
 * Booking always goes through TripService::scheduleIssue, which puts the
 * issue on the technician's open trip for that day (creating the trip, and a
 * link for it, when there is none). The hour lives here, on the booking:
 * trips have no time. Moving a booking keeps the old date as an
 * AssignmentDelay and moves the issue to the technician's trip for the new
 * day; the old day's trip goes when that leaves it empty and unused.
 *
 * A booking is `ended` (ended_at, ended_reason) when its issue is closed or
 * cancelled before the day comes (TripService::releaseFinishedIssue).
 */
class AssignmentService
{
    public function __construct(
        private TripService $trips,
        private IssueWorkflowService $workflow,
    ) {
    }

    /**
     * Schedule the work (contract: `schedule`): a kind=work booking, the
     * issue on the technician's trip, the technician on the issue, and the
     * issue → scheduled.
     *
     * @param  array{technician_id: int, date: string, time?: string|null, time_to?: string|null, expected_completion_date?: string|null, instructions?: string|null}  $data
     * @return array{assignment: Assignment, trip: Trip|null, token: string|null}
     */
    public function scheduleWork(TicketIssue $issue, array $data, User $by): array
    {
        return DB::transaction(function () use ($issue, $data, $by) {
            $issue = $this->workflow->lock($issue);
            $this->workflow->assertCan($issue, IssueWorkflowService::SCHEDULE);

            $result = $this->book(
                $issue,
                'work',
                Technician::query()->findOrFail($data['technician_id']),
                $data['date'],
                $data['time'] ?? null,
                $data['expected_completion_date'] ?? null,
                $data['instructions'] ?? null,
                $by,
                null,
                $data['time_to'] ?? null,
            );

            $issue->next_action = null;
            $issue->save();

            if ($issue->status !== IssueStatus::Scheduled) {
                TicketStatusService::changeIssueStatus($issue, IssueStatus::Scheduled);
            }

            return $result;
        });
    }

    /**
     * One booking: the Assignment, the issue on the technician's trip for
     * that day, and the technician put on the issue. The caller has checked
     * the status and moves it.
     *
     * @return array{assignment: Assignment, trip: Trip|null, token: string|null}
     */
    public function book(
        TicketIssue $issue,
        string $kind,
        Technician $technician,
        string $date,
        ?string $time,
        ?string $expectedCompletion,
        ?string $instructions,
        User $by,
        ?IssueInspection $inspection = null,
        ?string $timeTo = null,
    ): array {
        $assignment = new Assignment([
            'kind' => $kind,
            'technician_id' => $technician->id,
            'assigned_date' => Carbon::parse($date)->toDateString(),
            'assigned_hour' => self::time($time),
            'assigned_hour_to' => self::time($timeTo),
            'expected_completion_date' => $expectedCompletion ? Carbon::parse($expectedCompletion)->toDateString() : null,
            'issue_inspection_id' => $inspection?->id,
        ]);
        $assignment->created_by = $by->id;
        $assignment->save();
        $assignment->ticketIssues()->attach($issue->id);

        $scheduled = $this->trips->scheduleIssue($issue, $technician, $date, $time, $kind, $instructions, $by);

        $assignment->trip_id = $scheduled['trip']->id;
        $assignment->save();

        $issue->technicians()->syncWithoutDetaching([$technician->id => ['created_by' => $by->id]]);

        return ['assignment' => $assignment, 'trip' => $scheduled['trip'], 'token' => $scheduled['token']];
    }

    /**
     * Move a booking to another day and/or hour (contract:
     * `schedules/{assignment}/move`). The old day is kept as an
     * AssignmentDelay with the reason. When the DAY changes the issue leaves
     * the old trip (only while its task there is still pending -- a visit
     * that happened stays history) and goes on the technician's trip for the
     * new day. The issue's status does not change.
     *
     * @param  array{date: string, time?: string|null, time_to?: string|null, reason: string}  $data
     * @return array{assignment: Assignment, trip: Trip|null, token: string|null}
     */
    public function move(TicketIssue $issue, Assignment $assignment, array $data, User $by): array
    {
        return DB::transaction(function () use ($issue, $assignment, $data, $by) {
            $issue = $this->workflow->lock($issue);
            $this->workflow->assertCan($issue, IssueWorkflowService::MOVE);

            if ($assignment->mistaken) {
                $this->workflow->refuse('This booking was marked as entered by mistake, so it cannot be moved.');
            }
            if ($assignment->ended_at !== null) {
                $this->workflow->refuse('This booking ended when the issue was finished. Book the work again instead.');
            }

            $newDate = Carbon::parse($data['date'])->toDateString();
            $newHour = self::time($data['time'] ?? null);
            $newHourTo = self::time($data['time_to'] ?? null);
            $oldDate = $assignment->assigned_date?->toDateString();

            if ($newDate === $oldDate && $newHour === self::time($assignment->assigned_hour) && $newHourTo === self::time($assignment->assigned_hour_to)) {
                $this->workflow->refuse('The booking is already on that day and time.', 'date');
            }

            $delay = new AssignmentDelay([
                'assignment_id' => $assignment->id,
                'old_date' => $oldDate,
                'old_hour' => $assignment->assigned_hour,
                'new_date' => $newDate,
                'new_hour' => $newHour,
                'reason' => $data['reason'],
            ]);
            $delay->created_by = $by->id;
            $delay->save();

            $trip = $assignment->trip;
            $token = null;
            $kind = $assignment->kind ?? 'work';
            $technician = $assignment->technician;

            if ($newDate !== $oldDate && $technician !== null) {
                foreach ($assignment->ticketIssues()->get() as $onIt) {
                    if ($assignment->trip_id !== null) {
                        $this->leaveTrip($assignment->trip_id, $onIt, $kind);
                    }

                    $scheduled = $this->trips->scheduleIssue($onIt, $technician, $newDate, $newHour, $kind, null, $by);
                    $trip = $scheduled['trip'];
                    $token ??= $scheduled['token'];
                }
            }

            $assignment->assigned_date = $newDate;
            $assignment->assigned_hour = $newHour;
            $assignment->assigned_hour_to = $newHourTo;
            $assignment->trip_id = $trip?->id;
            $assignment->save();

            if ($kind === 'inspection' && $assignment->issue_inspection_id !== null) {
                IssueInspection::query()->whereKey($assignment->issue_inspection_id)->update([
                    'scheduled_date' => $newDate,
                    'scheduled_time' => $newHour,
                    'scheduled_time_to' => $newHourTo,
                ]);
            }

            return ['assignment' => $assignment, 'trip' => $trip, 'token' => $token];
        });
    }

    /**
     * Edit a booking (docs/MAINTENANCE.md §7): the old one is marked mistaken
     * and a new one takes its place -- technician, day, hours, expected
     * completion -- naming the one it replaces and who edited it. Its issues
     * leave the old trip (pending tasks only) and go on the technician's trip
     * for the day, its reschedules follow it, and an inspection booking moves
     * its inspection's technician and time with it. The issue's status does
     * not change. Unlike a move, no reschedule is written: the booking was
     * simply wrong.
     *
     * @param  array{technician_id?: int|null, date: string, time?: string|null, time_to?: string|null, expected_completion_date?: string|null}  $data
     * @return array{assignment: Assignment, trip: Trip|null, token: string|null}
     */
    public function edit(TicketIssue $issue, Assignment $assignment, array $data, User $by): array
    {
        return DB::transaction(function () use ($issue, $assignment, $data, $by) {
            $this->workflow->lock($issue);

            if ($assignment->mistaken) {
                $this->workflow->refuse('This booking was already edited or marked as a mistake.');
            }
            if ($assignment->ended_at !== null) {
                $this->workflow->refuse('This booking ended when the issue was finished. Book the work again instead.');
            }

            $technician = Technician::query()->findOrFail($data['technician_id'] ?? $assignment->technician_id);
            $newDate = Carbon::parse($data['date'])->toDateString();
            $changes = [
                'technician_id' => $technician->id,
                'assigned_date' => $newDate,
                'assigned_hour' => self::time($data['time'] ?? null),
                'assigned_hour_to' => self::time($data['time_to'] ?? null),
                'expected_completion_date' => empty($data['expected_completion_date']) ? null : Carbon::parse($data['expected_completion_date'])->toDateString(),
            ];
            if (! (clone $assignment)->forceFill($changes)->isDirty(array_keys($changes))) {
                $this->workflow->refuse('Nothing was changed.', 'date');
            }

            $kind = $assignment->kind ?? 'work';
            $oldTechnicianId = $assignment->technician_id;
            $moves = $technician->id !== $oldTechnicianId || $newDate !== $assignment->assigned_date?->toDateString();
            $onIt = $assignment->ticketIssues()->get();

            $revision = $assignment->reviseWith($changes, $by);
            $revision->ticketIssues()->attach($onIt->pluck('id')->all());

            $trip = $assignment->trip;
            $token = null;
            if ($moves) {
                foreach ($onIt as $each) {
                    if ($assignment->trip_id !== null) {
                        $this->leaveTrip($assignment->trip_id, $each, $kind);
                    }
                    $scheduled = $this->trips->scheduleIssue($each, $technician, $newDate, $changes['assigned_hour'], $kind, null, $by);
                    $trip = $scheduled['trip'];
                    $token ??= $scheduled['token'];
                }
            }
            $revision->trip_id = $trip?->id;
            $revision->save();

            AssignmentDelay::query()->where('assignment_id', $assignment->id)->update(['assignment_id' => $revision->id]);

            foreach ($onIt as $each) {
                $each->technicians()->syncWithoutDetaching([$technician->id => ['created_by' => $by->id]]);
                $stillBooked = $oldTechnicianId === $technician->id || $each->assignments()
                    ->where('assignments.technician_id', $oldTechnicianId)
                    ->where('assignments.mistaken', false)
                    ->whereNull('assignments.ended_at')
                    ->exists();
                if (! $stillBooked && $oldTechnicianId !== null) {
                    $each->technicians()->detach($oldTechnicianId);
                }
            }

            if ($kind === 'inspection' && $revision->issue_inspection_id !== null) {
                IssueInspection::query()->whereKey($revision->issue_inspection_id)->update([
                    'technician_id' => $technician->id,
                    'scheduled_date' => $newDate,
                    'scheduled_time' => $changes['assigned_hour'],
                    'scheduled_time_to' => $changes['assigned_hour_to'],
                ]);
            }

            return ['assignment' => $revision, 'trip' => $trip, 'token' => $token];
        });
    }

    /**
     * Take the issue off a trip for one purpose, while its task there is
     * still pending (TripService::removePendingTask: an empty stop nobody
     * went to goes too, and so does a trip left empty that was never used).
     */
    private function leaveTrip(int $tripId, TicketIssue $issue, string $purpose): void
    {
        TripStopIssue::query()
            ->whereHas('stop', fn ($q) => $q->where('trip_id', $tripId))
            ->where('ticket_issue_id', $issue->id)
            ->where('purpose', $purpose)
            ->where('task_status', 'pending')
            ->with('stop')
            ->get()
            ->each(fn (TripStopIssue $row) => $this->trips->removePendingTask($row));
    }

    /**
     * An hour as stored (HH:MM:SS), or null. Accepts HH:MM and HH:MM:SS.
     */
    public static function time(?string $time): ?string
    {
        if ($time === null || trim($time) === '') {
            return null;
        }

        return Carbon::createFromFormat(strlen(trim($time)) === 5 ? 'H:i' : 'H:i:s', trim($time))->format('H:i:s');
    }

    /**
     * A booked window as written in text: " at 09:00", " 09:00–11:00", or "".
     */
    public static function window(?string $from, ?string $to): string
    {
        $from = self::showTime($from);
        $to = self::showTime($to);
        if ($from === null) {
            return '';
        }

        return $to === null ? " at {$from}" : " {$from}–{$to}";
    }

    /**
     * A stored hour as shown (HH:MM), or null.
     */
    public static function showTime(?string $time): ?string
    {
        return $time === null || $time === '' ? null : substr($time, 0, 5);
    }
}
