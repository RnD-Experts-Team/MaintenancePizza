<?php

namespace App\Http\Controllers;

use App\Http\Requests\IssueApprovalEditRequest;
use App\Http\Requests\IssueDelayEditRequest;
use App\Http\Requests\IssueInfoRequestEditRequest;
use App\Http\Requests\IssueInspectionEditRequest;
use App\Http\Requests\IssueScheduleEditRequest;
use App\Http\Requests\WarrantyEditRequest;
use App\Models\Assignment;
use App\Models\AssignmentDelay;
use App\Models\IssueApproval;
use App\Models\IssueInfoRequest;
use App\Models\IssueInspection;
use App\Models\Store;
use App\Models\Ticket;
use App\Models\TicketIssue;
use App\Models\Warranty;
use App\Services\AssignmentService;
use App\Services\RecordRevisionService;
use App\Services\TicketIssueService;

/**
 * Editing an issue's records (docs/MAINTENANCE.md §7): the old version is
 * kept, marked mistaken, and a new one takes its place with who edited it.
 * Every action answers with the issue's full read, like the workflow steps
 * (plus `trip_link` when editing a booking made a new trip).
 */
class IssueRecordEditController extends Controller
{
    public function __construct(
        private RecordRevisionService $revisions,
        private AssignmentService $assignments,
        private TicketIssueService $issues,
    ) {
    }

    public function infoRequest(IssueInfoRequestEditRequest $request, Store $store, Ticket $ticket, TicketIssue $ticketIssue, IssueInfoRequest $infoRequest): array
    {
        $this->revisions->infoRequest($ticketIssue, $infoRequest, $request->validated(), $request->user());

        return $this->issues->respond($ticketIssue);
    }

    public function inspection(IssueInspectionEditRequest $request, Store $store, Ticket $ticket, TicketIssue $ticketIssue, IssueInspection $inspection): array
    {
        $this->revisions->inspection($ticketIssue, $inspection, $request->validated(), $request->user());

        return $this->issues->respond($ticketIssue);
    }

    public function approval(IssueApprovalEditRequest $request, Store $store, Ticket $ticket, TicketIssue $ticketIssue, IssueApproval $approval): array
    {
        $this->revisions->approval($ticketIssue, $approval, $request->validated(), $request->user());

        return $this->issues->respond($ticketIssue);
    }

    public function schedule(IssueScheduleEditRequest $request, Store $store, Ticket $ticket, TicketIssue $ticketIssue, Assignment $assignment): array
    {
        $edited = $this->assignments->edit($ticketIssue, $assignment, $request->validated(), $request->user());

        return $this->issues->respond($ticketIssue, $edited['token'], $edited['trip']);
    }

    public function delay(IssueDelayEditRequest $request, Store $store, Ticket $ticket, TicketIssue $ticketIssue, Assignment $assignment, AssignmentDelay $delay): array
    {
        $this->revisions->delay($ticketIssue, $delay, $request->validated('reason'), $request->user());

        return $this->issues->respond($ticketIssue);
    }

    /** A warranty reaches the ticket through its issues: answer with the one on this ticket. */
    public function warranty(WarrantyEditRequest $request, Store $store, Ticket $ticket, Warranty $warranty): array
    {
        $revision = $this->revisions->warranty($warranty, $request->validated(), $request->user());
        $issue = $revision->ticketIssues()->where('ticket_issues.ticket_id', $ticket->id)->firstOrFail();

        return $this->issues->respond($issue);
    }
}
