<?php

namespace App\Http\Controllers;

use App\Http\Requests\EditNoteRequest;
use App\Http\Requests\ReplaceAttachmentRequest;
use App\Models\Attachment;
use App\Models\Note;
use App\Models\Store;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AttachmentService;
use App\Services\NoteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

/**
 * Editing a note and replacing a file. The old version is marked mistaken and
 * kept as history; the new one takes its place and says who edited it. Bound
 * by id, so the same actions serve the global routes and the ticket ones
 * (whose requests check the note or file is on the ticket). A replaced
 * version is never bound (404): only the current one can be edited.
 */
class RevisionController extends Controller
{
    public function __construct(
        private NoteService $notes,
        private AttachmentService $attachments,
    ) {}

    public function note(EditNoteRequest $request, Note $note): JsonResponse
    {
        $revision = $this->notes->edit($note, $request->validated('body'), $this->user());

        return response()->json(['data' => $this->notes->present($revision)]);
    }

    public function attachment(ReplaceAttachmentRequest $request, Attachment $attachment): JsonResponse
    {
        $revision = $this->attachments->replace($attachment, $request->file('file'), $this->user());

        return response()->json(['data' => $this->attachments->present($revision)]);
    }

    /** The ticket routes; {store} is absent on a storeless ticket (as on the privacy route). */
    public function ticketNote(EditNoteRequest $request, Store $store, Ticket $ticket, Note $note): JsonResponse
    {
        return $this->note($request, $note);
    }

    public function ticketAttachment(ReplaceAttachmentRequest $request, Store $store, Ticket $ticket, Attachment $attachment): JsonResponse
    {
        return $this->attachment($request, $attachment);
    }

    private function user(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}
