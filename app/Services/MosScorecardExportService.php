<?php

namespace App\Services;

use App\Enums\FinalNoteType;
use App\Enums\IssueStatus;
use App\Enums\PaymentKind;
use App\Models\Assignment;
use App\Models\AssignmentDelay;
use App\Models\Attachment;
use App\Models\EquipmentGroup;
use App\Models\Issue;
use App\Models\IssueApproval;
use App\Models\IssueInfoRequest;
use App\Models\IssueInspection;
use App\Models\IssueStatusChange;
use App\Models\Note;
use App\Models\Payment;
use App\Models\Technician;
use App\Models\Ticket;
use App\Models\TicketIssue;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The CSV files the MOS scorecard workbook reads. They carry facts only: the
 * weeks, the score bands and the weights are the workbook's.
 *
 * DAYS are the stores' (America/New_York), not UTC: a target date is saved as
 * midnight there, so in UTC it would already be the next morning.
 *
 * Yes/no columns are 1 and 0, so the workbook can add them up. Issues of
 * deleted tickets are left out.
 */
class MosScorecardExportService
{
    private const TIMEZONE = 'America/New_York';

    private const IN_HOUSE = 'in-house';

    /** The equipment group of issues that belong to no equipment type. */
    private const OTHER_GROUP = 'Other';

    public function __construct(private MaintenanceReportsService $reports, private IssueWorkflowService $workflow)
    {
    }

    /**
     * Every issue the range can need: still open, finished since the start, or
     * due since the start. Submitted after the range: left out.
     */
    public function issues(CarbonInterface $start, CarbonInterface $end): StreamedResponse
    {
        [$from, $until] = $this->bounds($start, $end);
        $inHouse = $this->inHouseCoverage();

        $issues = $this->liveIssues($from, $until)
            ->with([
                'ticket.store', 'ticket.storageLocation', 'paymentLines.payment.attachments',
                'issue' => fn ($q) => $q->withTrashed(),
                'notes' => fn ($q) => $q->where('type', FinalNoteType::FinalNotes->value),
                'assignments' => fn ($q) => $q->where('mistaken', false)->where('kind', 'work')->orderBy('assignments.id'),
                'assignments.technician.category',
                'statusChanges' => fn ($q) => $q->whereIn('to_status', IssueStatus::terminal())->orderByDesc('id'),
                'statusChanges.creator',
            ])
            ->orderBy('id')
            ->get();

        return $this->csv('mos_scorecard_issues', [
            'Issue Row ID', 'Ticket ID', 'Store', 'Issue', 'Priority', 'Impact', 'Status', 'Resolution',
            'Submitted Date', 'Target Date', 'Finished Date', 'Finished By',
            'Closing Note', 'Work Notes', 'Cost Recorded',
            'First Booked Date', 'First Booked Technician', 'First Booked In-House', 'In-House Available',
        ], $issues->map(function (TicketIssue $issue) use ($inHouse): array {
            $checklist = collect($this->workflow->checklist($issue))->pluck('done', 'key');
            $booking = $issue->assignments->first();

            return [
                $issue->id,
                $issue->ticket_id,
                $issue->ticket->placeLabel(),
                $issue->displayTitle(),
                ($issue->assigned_priority ?? $issue->priority)?->label(),
                $issue->impact?->value,
                $issue->status->label(),
                $issue->resolution?->label(),
                $this->day($issue->created_at),
                $this->day($issue->target_completion_at),
                $this->day($this->finishedAt($issue)),
                $issue->status->isTerminal() ? $issue->statusChanges->first()?->creator?->name : null,
                (int) $issue->notes->contains(fn (Note $n) => trim((string) $n->body) !== ''),
                (int) $checklist['notes_completed'],
                (int) $checklist['cost_recorded'],
                $this->day($booking?->created_at),
                $booking?->technician?->name,
                $booking === null ? null : (int) $this->isInHouse($booking->technician),
                (int) isset($inHouse[$issue->ticket->store_id.':'.$issue->issue_id]),
            ];
        }));
    }

    /**
     * One row per issue per whole day it was open, and whether the office
     * touched it that day. The day it was submitted, the day it finished and
     * today (not over yet) are not counted.
     *
     * A touch is anything the office writes on the issue: a status change, a
     * note (on the issue or its ticket), a file, a question to the store, an
     * inspection, an approval, or booking / moving a visit.
     */
    public function dailyUpdates(CarbonInterface $start, CarbonInterface $end): StreamedResponse
    {
        [$from, $until] = $this->bounds($start, $end);
        $until = $until->min(CarbonImmutable::now(self::TIMEZONE)->startOfDay());

        $issues = $this->liveIssues($from, $until)->with(['ticket.store', 'ticket.storageLocation', 'issue' => fn ($q) => $q->withTrashed()])
            ->orderBy('id')->get();
        $touched = $this->touchedDays($from, $until);

        $rows = [];
        foreach ($issues as $issue) {
            $submitted = $this->day($issue->created_at);
            $finished = $this->day($this->finishedAt($issue));

            for ($day = $from; $day->lt($until); $day = $day->addDay()) {
                $date = $day->toDateString();
                if ($date <= $submitted || ($finished !== null && $date >= $finished)) {
                    continue;
                }
                $rows[] = [
                    $date,
                    $issue->id,
                    $issue->ticket_id,
                    $issue->ticket->placeLabel(),
                    $issue->displayTitle(),
                    (int) (isset($touched['issue:'.$issue->id][$date]) || isset($touched['ticket:'.$issue->ticket_id][$date])),
                ];
            }
        }

        return $this->csv('mos_scorecard_daily_updates', ['Date', 'Issue Row ID', 'Ticket ID', 'Store', 'Issue', 'Updated'], $rows);
    }

    /**
     * The payments dated in the range, mistaken ones included: a payment that
     * had to be undone is an invoice that was not checked. Refunds are left out.
     */
    public function payments(CarbonInterface $start, CarbonInterface $end): StreamedResponse
    {
        $payments = Payment::query()
            ->where('kind', PaymentKind::Payment)
            ->whereDate('paid_at', '>=', $start->toDateString())
            ->whereDate('paid_at', '<=', $end->toDateString())
            ->with(['technician.category', 'supplier', 'lines.store', 'lines.ticketIssues'])
            ->withExists('attachments')
            ->orderBy('paid_at')->orderBy('id')
            ->get();

        return $this->csv('mos_scorecard_payments', [
            'Payment ID', 'Paid Date', 'Paid To', 'Technician Category', 'Outside Vendor', 'Total',
            'Invoice Attached', 'Linked To Ticket', 'Mistaken', 'Stores',
        ], $payments->map(fn (Payment $payment): array => [
            $payment->id,
            $payment->paid_at->toDateString(),
            $payment->paidTo()['name'] ?? null,
            $payment->technician?->category?->name,
            (int) ! $this->isInHouse($payment->technician),
            $payment->total,
            (int) $payment->attachments_exists,
            (int) $payment->lines->contains(fn ($line) => $line->ticketIssues->isNotEmpty()),
            (int) $payment->mistaken,
            $payment->lines->map(fn ($line) => $line->store?->store_number)->filter()->unique()->sort()->implode(';'),
        ]));
    }

    /**
     * Who can be called, by equipment group: a technician is a contact of a
     * group when one of his issues belongs to it. Issues of no equipment type
     * count under "Other". Every group has at least one row, so a group nobody
     * covers still shows (with no technician).
     */
    public function coverage(): StreamedResponse
    {
        $groups = EquipmentGroup::query()->orderBy('sort_order')->orderBy('id')->get();
        $groupsByIssue = DB::table('equipment_type_issue as l')
            ->join('equipment_types as t', 't.id', '=', 'l.equipment_type_id')
            ->whereNull('t.deleted_at')
            ->get(['l.issue_id', 't.equipment_group_id'])
            ->groupBy('issue_id')
            ->map(fn (Collection $links) => $links->pluck('equipment_group_id')->unique()->all());
        $other = $groups->firstWhere('name', self::OTHER_GROUP)?->id;
        $liveIssues = Issue::query()->pluck('id')->flip();

        $contacts = [];
        $technicians = Technician::query()->has('abilities')->with(['abilities', 'category', 'coverageStores'])->orderBy('id')->get();
        foreach ($technicians as $technician) {
            foreach ($technician->abilities as $ability) {
                if (! isset($liveIssues[$ability->issue_id])) {
                    continue;
                }
                foreach ($groupsByIssue[$ability->issue_id] ?? [$other] as $groupId) {
                    $contacts[$groupId][$technician->id] = [$technician, ($contacts[$groupId][$technician->id][1] ?? 0) + 1];
                }
            }
        }

        $rows = [];
        foreach ($groups as $group) {
            foreach ($contacts[$group->id] ?? [[null, 0]] as [$technician, $covered]) {
                $rows[] = [
                    $group->name,
                    $technician?->id,
                    $technician?->name,
                    $technician?->category?->name,
                    $technician?->phone,
                    $covered,
                    $technician?->coverageStores->count() ?? 0,
                ];
            }
        }

        return $this->csv('mos_scorecard_coverage', [
            'Category', 'Technician ID', 'Technician', 'Technician Category', 'Phone', 'Issues Covered', 'Stores Covered',
        ], $rows);
    }

    // ------------------------------------------------------------- Helpers

    /**
     * The range as instants: its first midnight, and the midnight after it.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function bounds(CarbonInterface $start, CarbonInterface $end): array
    {
        return [
            CarbonImmutable::parse($start->toDateString(), self::TIMEZONE),
            CarbonImmutable::parse($end->toDateString(), self::TIMEZONE)->addDay(),
        ];
    }

    private function day(?CarbonInterface $at): ?string
    {
        return $at === null ? null : CarbonImmutable::instance($at)->setTimezone(self::TIMEZONE)->toDateString();
    }

    private function finishedAt(TicketIssue $issue): ?CarbonInterface
    {
        return $issue->status->isTerminal() ? ($issue->closed_at ?? $issue->updated_at) : null;
    }

    /** @return Builder<TicketIssue> */
    private function liveIssues(CarbonImmutable $from, CarbonImmutable $until): Builder
    {
        return TicketIssue::query()
            ->whereHas('ticket')
            ->where('created_at', '<', $until->utc())
            ->where(fn (Builder $q) => $q->whereNotIn('status', IssueStatus::terminal())
                ->orWhere('closed_at', '>=', $from->utc())
                ->orWhere('target_completion_at', '>=', $from->utc()));
    }

    /**
     * The days the office touched each issue, and each ticket as a whole.
     *
     * @return array<string, array<string, true>>
     */
    private function touchedDays(CarbonImmutable $from, CarbonImmutable $until): array
    {
        $office = array_keys($this->reports->mosUserIds());
        $days = [];
        $touch = function (string $key, CarbonInterface $at) use (&$days): void {
            $days[$key][$this->day($at)] = true;
        };
        $byOffice = fn (Builder $q, string $by = 'created_by') => $q->whereIn($by, $office)
            ->where('created_at', '>=', $from->utc())->where('created_at', '<', $until->utc());

        foreach ([[IssueStatusChange::class, 'created_by'], [IssueInfoRequest::class, 'asked_by'], [IssueInspection::class, 'created_by'], [IssueApproval::class, 'created_by']] as [$model, $by]) {
            foreach ($byOffice($model::query(), $by)->get(['ticket_issue_id', 'created_at']) as $row) {
                $touch('issue:'.$row->ticket_issue_id, $row->created_at);
            }
        }

        foreach ([[Note::class, 'notable'], [Attachment::class, 'attachable']] as [$model, $owner]) {
            foreach ([[TicketIssue::class, 'issue:'], [Ticket::class, 'ticket:']] as [$type, $key]) {
                $rows = $byOffice($model::query()->where($owner.'_type', (new $type)->getMorphClass()))->get([$owner.'_id', 'created_at']);
                foreach ($rows as $row) {
                    $touch($key.$row->{$owner.'_id'}, $row->created_at);
                }
            }
        }

        foreach ($byOffice(Assignment::query())->with('ticketIssues:id')->get() as $booking) {
            $booking->ticketIssues->each(fn (TicketIssue $issue) => $touch('issue:'.$issue->id, $booking->created_at));
        }
        foreach ($byOffice(AssignmentDelay::query())->with('assignment.ticketIssues:id')->get() as $move) {
            $move->assignment?->ticketIssues->each(fn (TicketIssue $issue) => $touch('issue:'.$issue->id, $move->created_at));
        }

        return $days;
    }

    /**
     * "store id:issue id" for every kind of job one of our own technicians
     * covers at that store.
     *
     * @return array<string, true>
     */
    private function inHouseCoverage(): array
    {
        $covered = [];
        $technicians = Technician::query()->with(['category', 'abilities', 'coverageStores'])->has('abilities')->get()
            ->filter(fn (Technician $t) => $this->isInHouse($t));
        foreach ($technicians as $technician) {
            foreach ($technician->coverageStores as $store) {
                foreach ($technician->abilities as $ability) {
                    $covered[$store->id.':'.$ability->issue_id] = true;
                }
            }
        }

        return $covered;
    }

    private function isInHouse(?Technician $technician): bool
    {
        return mb_strtolower((string) $technician?->category?->name) === self::IN_HOUSE;
    }

    /**
     * @param  array<int, string>  $headers
     * @param  iterable<array<int, mixed>>  $rows
     */
    private function csv(string $name, array $headers, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($headers, $rows): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, $headers, ',', '"', '');
            foreach ($rows as $row) {
                fputcsv($handle, array_map($this->cell(...), $row), ',', '"', '');
            }
            fclose($handle);
        }, $name.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Names and titles are typed by people, so anything a spreadsheet would run
     * as a formula gets a quote in front. Plain numbers and phones are left alone.
     */
    private function cell(mixed $value): string
    {
        $value = (string) $value;

        return preg_match('/^[=@\t\r]|^[+\-](?![\d\s().\-]*$)/', $value) === 1 ? "'{$value}" : $value;
    }
}
