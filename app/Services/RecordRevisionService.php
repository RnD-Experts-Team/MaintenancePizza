<?php

namespace App\Services;

use App\Enums\ApprovalDecision;
use App\Enums\InspectionStatus;
use App\Models\Assignment;
use App\Models\AssignmentDelay;
use App\Models\IssueApproval;
use App\Models\IssueInfoRequest;
use App\Models\IssueInspection;
use App\Models\PaymentLine;
use App\Models\TicketIssue;
use App\Models\User;
use App\Models\Warranty;
use Illuminate\Support\Facades\DB;

/**
 * Editing an issue's records (docs/MAINTENANCE.md §7). An edit never changes
 * a row in place and never moves the issue's status: the old version is
 * marked mistaken (every count and sum already leaves mistaken rows out) and
 * a new version takes its place, naming the one it replaces and who edited it
 * (Revisable::reviseWith). Bookings are edited in AssignmentService, which
 * owns the trips; technician purchases in TechnicianPurchaseService.
 */
class RecordRevisionService
{
    public function __construct(private IssueWorkflowService $workflow) {}

    /**
     * The question, and the answer once there is one.
     *
     * @param  array{question: string, answer?: string|null, answered_by_name?: string|null}  $data
     */
    public function infoRequest(TicketIssue $issue, IssueInfoRequest $request, array $data, User $by): IssueInfoRequest
    {
        return DB::transaction(function () use ($issue, $request, $data, $by) {
            $this->workflow->lock($issue);
            $this->assertLive($request->mistaken, 'This question was already edited or marked as a mistake.');

            $changes = ['question' => trim($data['question'])];
            if (array_key_exists('answer', $data) && $data['answer'] !== null) {
                if ($request->answered_at === null) {
                    $this->workflow->refuse('This question has no answer yet: answer it instead.', 'answer');
                }
                $changes['answer'] = trim($data['answer']);
                $changes['answered_by_name'] = InfoRequestService::name($data['answered_by_name'] ?? null);
            }

            $this->assertChanged($request, $changes, 'question');

            return $request->reviseWith($changes, $by);
        });
    }

    /**
     * The fee, and once it is done what it found. Everything that names the
     * inspection -- its booking, approvals, payment lines -- follows it to the
     * new version, so "is it paid" and "which quote" keep their answers.
     *
     * @param  array{inspection_fee?: string|float|null, findings?: string|null, recommended_repair?: string|null, parts_needed?: string|null, estimated_cost?: string|float|null}  $data
     */
    public function inspection(TicketIssue $issue, IssueInspection $inspection, array $data, User $by): IssueInspection
    {
        return DB::transaction(function () use ($issue, $inspection, $data, $by) {
            $this->workflow->lock($issue);
            $this->assertLive($inspection->mistaken, 'This inspection was already edited or marked as a mistake.');

            $changes = [];
            if (array_key_exists('inspection_fee', $data)) {
                $changes['inspection_fee'] = self::money($data['inspection_fee']);
            }

            $results = ['findings', 'recommended_repair', 'parts_needed', 'estimated_cost'];
            $sentResults = array_intersect($results, array_keys($data));
            if ($sentResults !== []) {
                if ($inspection->status !== InspectionStatus::Done) {
                    $this->workflow->refuse('This inspection has no result yet: record the result instead.', 'findings');
                }
                if (trim((string) ($data['findings'] ?? $inspection->findings)) === '') {
                    $this->workflow->refuse('Say what the inspection found.', 'findings');
                }
                foreach ($sentResults as $field) {
                    $changes[$field] = $field === 'estimated_cost' ? self::money($data[$field]) : self::text($data[$field]);
                }
            }

            $this->assertChanged($inspection, $changes, 'inspection_fee');

            $revision = $inspection->reviseWith($changes, $by);

            Assignment::query()->where('issue_inspection_id', $inspection->id)->update(['issue_inspection_id' => $revision->id]);
            IssueApproval::query()->where('issue_inspection_id', $inspection->id)->update(['issue_inspection_id' => $revision->id]);
            PaymentLine::query()->where('issue_inspection_id', $inspection->id)->update(['issue_inspection_id' => $revision->id]);

            return $revision;
        });
    }

    /**
     * The decision as it should have been recorded. The level follows the
     * amount; when it was decided stays.
     *
     * @param  array{amount: string|float, decision: string, approver_name: string, note?: string|null, inspection_id?: int|null}  $data
     */
    public function approval(TicketIssue $issue, IssueApproval $approval, array $data, User $by): IssueApproval
    {
        return DB::transaction(function () use ($issue, $approval, $data, $by) {
            $this->workflow->lock($issue);
            $this->assertLive($approval->mistaken, 'This decision was already edited or marked as a mistake.');

            $level = $this->workflow->approvalLevelFor($data['amount']);
            $changes = [
                'amount' => $level['amount'],
                'level' => $level['level'],
                'decision' => ApprovalDecision::from($data['decision']),
                'approver_name' => trim($data['approver_name']),
                'note' => self::text($data['note'] ?? null),
                'issue_inspection_id' => isset($data['inspection_id']) ? (int) $data['inspection_id'] : null,
            ];

            $this->assertChanged($approval, $changes, 'amount');

            return $approval->reviseWith($changes, $by);
        });
    }

    /** Why a booking was moved (the move itself -- days and hours -- is what happened). */
    public function delay(TicketIssue $issue, AssignmentDelay $delay, string $reason, User $by): AssignmentDelay
    {
        return DB::transaction(function () use ($issue, $delay, $reason, $by) {
            $this->workflow->lock($issue);
            $this->assertLive($delay->mistaken, 'This reschedule was already edited or marked as a mistake.');

            $changes = ['reason' => trim($reason)];
            $this->assertChanged($delay, $changes, 'reason');

            return $delay->reviseWith($changes, $by);
        });
    }

    /**
     * What the warranty covers and until when. It stays on the same issues.
     *
     * @param  array{body: string, expiry_date: string}  $data
     */
    public function warranty(Warranty $warranty, array $data, User $by): Warranty
    {
        return DB::transaction(function () use ($warranty, $data, $by) {
            $this->assertLive($warranty->mistaken, 'This warranty was already edited or marked as a mistake.');

            $changes = [
                'body' => trim($data['body']),
                'expiry_date' => \Illuminate\Support\Carbon::parse($data['expiry_date'])->toDateString(),
            ];
            $this->assertChanged($warranty, $changes, 'body');

            $issueIds = $warranty->ticketIssues()->pluck('ticket_issues.id')->all();
            $revision = $warranty->reviseWith($changes, $by);
            $revision->ticketIssues()->attach($issueIds);

            return $revision;
        });
    }

    private function assertLive(bool $mistaken, string $message): void
    {
        if ($mistaken) {
            $this->workflow->refuse($message);
        }
    }

    /**
     * Refuse an edit that changes nothing.
     *
     * @param  array<string, mixed>  $changes
     */
    private function assertChanged(\Illuminate\Database\Eloquent\Model $record, array $changes, string $field): void
    {
        $probe = (clone $record)->forceFill($changes);
        if (! $probe->isDirty(array_keys($changes))) {
            $this->workflow->refuse('Nothing was changed.', $field);
        }
    }

    private static function text(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private static function money(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : number_format((float) $value, 2, '.', '');
    }
}
