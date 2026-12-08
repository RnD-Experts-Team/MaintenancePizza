<?php

namespace App\Services;

use App\Enums\FinalNoteType;
use App\Models\Assignment;
use App\Models\AssignmentDelay;
use App\Models\IssueApproval;
use App\Models\IssueInfoRequest;
use App\Models\IssueInspection;
use App\Models\Attachment;
use App\Models\Note;
use App\Models\Ticket;
use App\Models\TicketIssue;
use App\Models\User;
use App\Models\Warranty;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates and presents the polymorphic free-text notes that any entity can
 * carry. A note may itself have file attachments, which are persisted through
 * AttachmentService (the same pipeline the workflow records use).
 *
 * A note on a ticket can be private ("locked", MOS only). Private notes never
 * appear in the notes embedded in other reads (presentMany); they come only
 * from the ticket's "all notes" endpoint, which the auth rules give to those
 * allowed to see them. Their files are hidden with them.
 */
class NoteService
{
    /** What can carry a note on a ticket, under the name the API gives it. */
    private const TICKET_OWNERS = [
        Ticket::class => 'ticket',
        TicketIssue::class => 'ticket_issue',
        Assignment::class => 'assignment',
        AssignmentDelay::class => 'assignment_delay',
        IssueInfoRequest::class => 'info_request',
        IssueInspection::class => 'inspection',
        IssueApproval::class => 'approval',
        Warranty::class => 'warranty',
    ];

    public function __construct(private AttachmentService $attachments) {}

    /**
     * Attach a note (and any files) to an owning model exposing a `notes()`
     * morphMany relation.
     *
     * @param  array<int, UploadedFile>  $files
     */
    public function store(Model $owner, string $body, ?string $type, array $files, bool $isPrivate = false): Note
    {
        $note = DB::transaction(function () use ($owner, $body, $type, $files, $isPrivate) {
            $note = $owner->notes()->make(['body' => $body, 'type' => $type]);
            $note->created_by = Auth::id();

            if ($isPrivate) {
                $note->is_private = true;
                $note->locked_by = Auth::id();
                $note->locked_at = now();
            }

            $note->save();

            $this->attachments->store($note, $files);

            return $note;
        });

        return $note->load(['attachments.creator', 'creator', 'locker']);
    }

    /**
     * Edit a note: the old version is marked mistaken (kept as history and
     * left out of every list and count) and the new one takes its place --
     * same owner, type, privacy, author and position -- naming the version it
     * replaces and who edited it. Its files move to the new version.
     */
    public function edit(Note $note, string $body, User $by): Note
    {
        if ($note->mistaken) {
            throw ValidationException::withMessages(['status' => 'This note was already edited.']);
        }
        if (trim($body) === trim($note->body)) {
            throw ValidationException::withMessages(['body' => 'The note already says this.']);
        }

        $revision = DB::transaction(function () use ($note, $body, $by) {
            $revision = $note->replicate(['mistaken', 'revision_of_id', 'edited_by']);
            $revision->body = $body;
            $revision->revision_of_id = $note->id;
            $revision->edited_by = $by->id;
            // Keeps its place among the notes; the edit time is when the old one was replaced.
            $revision->created_at = $note->created_at;
            $revision->save();

            Attachment::query()
                ->where('attachable_type', $note->getMorphClass())
                ->where('attachable_id', $note->id)
                ->update(['attachable_id' => $revision->id]);

            $note->mistaken = true;
            $note->save();

            return $revision;
        });

        return $revision->load(['attachments.creator', 'creator', 'locker', 'editor']);
    }

    /**
     * Lock (private, MOS only) or unlock a note. Records who did it, and when.
     */
    public function setPrivacy(Note $note, bool $isPrivate): Note
    {
        $note->is_private = $isPrivate;
        $note->locked_by = Auth::id();
        $note->locked_at = now();
        $note->save();

        return $note->load(['attachments.creator', 'creator', 'locker']);
    }

    /**
     * Every note on a ticket -- on the ticket, its issues, and the records on
     * those issues -- oldest first. Private ones only when asked for.
     *
     * @return Collection<int, Note>
     */
    public function ticketNotes(Ticket $ticket, bool $withPrivate): Collection
    {
        return $this->onTicket($ticket)
            ->when(!$withPrivate, fn (Builder $q) => $q->where('is_private', false))
            ->with(['attachments.creator', 'creator', 'locker'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    public function isOnTicket(Note $note, Ticket $ticket): bool
    {
        return $this->onTicket($ticket)->whereKey($note->id)->exists();
    }

    /** A file on the ticket: on something the ticket holds, or on one of its notes. */
    public function attachmentIsOnTicket(Attachment $attachment, Ticket $ticket): bool
    {
        if ($attachment->attachable_type === (new Note())->getMorphClass()) {
            return $this->onTicket($ticket)->whereKey($attachment->attachable_id)->exists();
        }

        $holders = $this->ticketHolders($ticket);
        foreach ($holders as $class => $ids) {
            if ((new $class())->getMorphClass() === $attachment->attachable_type && in_array((int) $attachment->attachable_id, $ids, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function present(Note $note): array
    {
        $type = $note->type ? FinalNoteType::tryFrom($note->type) : null;

        return [
            'id' => $note->id,
            'type' => $note->type,
            // Friendly label when the type is a known FinalNoteType, else null.
            'type_label' => $type?->label(),
            'body' => $note->body,
            'is_private' => (bool) $note->is_private,
            'locked_by' => $note->locked_by,
            'locked_at' => $note->locked_at,
            'locker' => $note->relationLoaded('locker') && $note->locker
                ? ['id' => $note->locker->id, 'name' => $note->locker->name]
                : null,
            'attachments' => $this->attachments->presentMany($note),
            'created_by' => $note->created_by,
            'creator' => $note->relationLoaded('creator') && $note->creator
                ? [
                    'id' => $note->creator->id,
                    'name' => $note->creator->name,
                    'email' => $note->creator->email,
                ]
                : null,
            'created_at' => $note->created_at,
            'updated_at' => $note->updated_at,
            ...$this->presentRevision($note),
        ];
    }

    /**
     * An edited note: who edited it, when, and what it said before (newest
     * first, each with who wrote that version). Nothing for a note never edited.
     *
     * @return array{edited_by: array{id: int, name: string}|null, edited_at: mixed, history: array<int, array<string, mixed>>}
     */
    private function presentRevision(Note $note): array
    {
        if ($note->revision_of_id === null) {
            return ['edited_by' => null, 'edited_at' => null, 'history' => []];
        }

        $history = $note->history();
        $names = User::query()
            ->whereIn('id', array_filter([$note->edited_by, ...array_map(fn (Note $v) => $v->edited_by ?? $v->created_by, $history)]))
            ->pluck('name', 'id');
        $person = fn (?int $id) => $id !== null && $names->has($id) ? ['id' => $id, 'name' => $names[$id]] : null;

        return [
            'edited_by' => $person($note->edited_by),
            'edited_at' => $history[0]->updated_at ?? null,
            'history' => array_map(fn (Note $v) => [
                'id' => $v->id,
                'body' => $v->body,
                'written_by' => $person($v->edited_by ?? $v->created_by),
                'replaced_at' => $v->updated_at,
            ], $history),
        ];
    }

    /**
     * A note from ticketNotes(), with what it is on -- so a screen can put it
     * under the right issue or record.
     *
     * @return array<string, mixed>
     */
    public function presentOnTicket(Note $note): array
    {
        return $this->present($note) + [
            'owner' => [
                'type' => self::TICKET_OWNERS[$note->notable_type] ?? null,
                'id' => $note->notable_id,
            ],
        ];
    }

    /**
     * Present a model's loaded `notes` relation, or null when not loaded.
     * Never the private ones -- see the class comment.
     *
     * @return array<int, array<string, mixed>>|null
     */
    public function presentMany(Model $owner): ?array
    {
        if (! $owner->relationLoaded('notes')) {
            return null;
        }

        return $owner->notes
            ->reject(fn (Note $n) => (bool) $n->is_private)
            ->map(fn (Note $n) => $this->present($n))
            ->values()
            ->all();
    }

    /**
     * Everything on a ticket that can hold notes and files: the ticket, its
     * issues, the records on those issues, and reschedules of its bookings --
     * as [model class => ids]. Records reach a ticket through its issues.
     *
     * @return array<class-string<Model>, array<int, int>>
     */
    public function ticketHolders(Ticket $ticket): array
    {
        $onTicket = fn (Builder $q) => $q->where('ticket_issues.ticket_id', $ticket->id);
        $assignmentIds = Assignment::query()->whereHas('ticketIssues', $onTicket)->pluck('id')->all();
        $issueIds = $ticket->ticketIssues()->pluck('id')->all();

        return [
            Ticket::class => [$ticket->id],
            TicketIssue::class => $issueIds,
            Assignment::class => $assignmentIds,
            AssignmentDelay::class => AssignmentDelay::query()->whereIn('assignment_id', $assignmentIds)->pluck('id')->all(),
            IssueInfoRequest::class => IssueInfoRequest::query()->whereIn('ticket_issue_id', $issueIds)->pluck('id')->all(),
            IssueInspection::class => IssueInspection::query()->whereIn('ticket_issue_id', $issueIds)->pluck('id')->all(),
            IssueApproval::class => IssueApproval::query()->whereIn('ticket_issue_id', $issueIds)->pluck('id')->all(),
            Warranty::class => Warranty::query()->whereHas('ticketIssues', $onTicket)->pluck('id')->all(),
        ];
    }

    /**
     * @return Builder<Note>
     */
    private function onTicket(Ticket $ticket): Builder
    {
        $holders = $this->ticketHolders($ticket);

        return Note::query()->where(function (Builder $q) use ($holders) {
            foreach ($holders as $class => $ids) {
                if ($ids !== []) {
                    $q->orWhere(fn (Builder $w) => $w->where('notable_type', $class)->whereIn('notable_id', $ids));
                }
            }
        });
    }
}
