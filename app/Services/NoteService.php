<?php

namespace App\Services;

use App\Enums\FinalNoteType;
use App\Models\Assignment;
use App\Models\AssignmentDelay;
use App\Models\IssueApproval;
use App\Models\IssueInfoRequest;
use App\Models\IssueInspection;
use App\Models\Note;
use App\Models\NoteRevision;
use App\Models\Ticket;
use App\Models\TicketIssue;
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
 * A note on a ticket can be edited after it was posted (update()). What it
 * said before is kept as a NoteRevision, so the Activity feed can mark it
 * edited and show the version it replaced; photos taken off are soft-deleted,
 * so the revision that names them still reads back.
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

    /** What a note needs loaded to be presented in full, revisions included. */
    private const WITH = ['attachments.creator', 'creator', 'locker', 'revisions.editor'];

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

        return $note->load(self::WITH);
    }

    /**
     * Edit an update already posted: the same three things the "Add update"
     * dialog asks for -- the text, who can see it, and its photos.
     *
     * What the note said before is kept first, as a revision, so the Activity
     * feed can show that it was edited and what it replaced. Photos taken off
     * are soft-deleted, never destroyed: the revision that names them still
     * reads back, links and all.
     *
     * @param  array<int, UploadedFile>  $files  photos to add
     * @param  array<int, int>  $removeAttachmentIds  photos to take off
     */
    public function update(
        Note $note,
        string $body,
        ?bool $isPrivate,
        array $files = [],
        array $removeAttachmentIds = [],
    ): Note {
        $note->loadMissing(['attachments.creator']);

        DB::transaction(function () use ($note, $body, $isPrivate, $files, $removeAttachmentIds) {
            $this->snapshot($note);

            $this->removeAttachments($note, $removeAttachmentIds);

            $note->body = $body;

            // Only a real change to who can see it re-stamps the lock, so the
            // feed keeps saying who hid it and when, not who last fixed a typo.
            if ($isPrivate !== null && $isPrivate !== (bool) $note->is_private) {
                $note->is_private = $isPrivate;
                $note->locked_by = Auth::id();
                $note->locked_at = now();
            }

            $note->edited_at = now();
            $note->save();

            $this->attachments->store($note, $files);
        });

        return $note->fresh()->load(self::WITH);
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

        return $note->load(self::WITH);
    }

    /**
     * Freeze what the note is right now, before an edit changes it.
     */
    private function snapshot(Note $note): void
    {
        NoteRevision::query()->create([
            'note_id' => $note->id,
            'snapshot' => [
                'body' => $note->body,
                'is_private' => (bool) $note->is_private,
                'attachments' => $this->attachments->presentMany($note) ?? [],
            ],
            'edited_by' => Auth::id(),
        ]);
    }

    /**
     * Take the named photos off the note. Soft-deleted, so the revision that
     * names them still reads back. An id that is not this note's is a 422 --
     * the same answer a payment edit gives.
     *
     * @param  array<int, int>  $ids
     */
    private function removeAttachments(Note $note, array $ids): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        if ($ids === []) {
            return;
        }

        $found = $note->attachments()->whereKey($ids)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $missing = array_values(array_diff($ids, $found));

        if ($missing !== []) {
            throw ValidationException::withMessages([
                'remove_attachment_ids' => "File #{$missing[0]} is not on this note.",
            ]);
        }

        $note->attachments()->whereKey($ids)->delete();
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
            ->with(self::WITH)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    public function isOnTicket(Note $note, Ticket $ticket): bool
    {
        return $this->onTicket($ticket)->whereKey($note->id)->exists();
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
            // When it was last edited; null on a note nobody has touched.
            // Not updated_at: locking a note moves that one too.
            'edited_at' => $note->edited_at,
            // Every earlier version, NEWEST FIRST, each as the note was
            // before that edit. `null` where the read did not load them --
            // `edited_at` always tells the truth about whether there are any.
            'revisions' => $note->relationLoaded('revisions')
                ? $note->revisions
                    ->sortByDesc('id')
                    ->map(fn (NoteRevision $r) => $this->revision($r))
                    ->values()
                    ->all()
                : null,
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
        ];
    }

    /**
     * One earlier version of a note: what it said, who could see it, the
     * photos it carried, and who replaced it.
     *
     * @return array<string, mixed>
     */
    private function revision(NoteRevision $revision): array
    {
        $snapshot = (array) $revision->snapshot;

        return [
            'id' => $revision->id,
            'body' => $snapshot['body'] ?? null,
            'is_private' => (bool) ($snapshot['is_private'] ?? false),
            'attachments' => $snapshot['attachments'] ?? [],
            'edited_by' => $revision->relationLoaded('editor') && $revision->editor
                ? ['id' => $revision->editor->id, 'name' => $revision->editor->name]
                : null,
            'created_at' => $revision->created_at,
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
