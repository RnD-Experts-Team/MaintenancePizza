<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ChecksTicketRecord;
use App\Services\NoteService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Edit an update already on a ticket: the same three things the "Add update"
 * dialog asks for -- the text, who can see it, and its photos -- plus the
 * photos to take off. Who may is the auth rule's business, as for locking;
 * this checks the note is on the ticket in the URL (404 if not).
 *
 * `body` is required: an update with no text is not an update. Leave
 * `is_private` out to keep the note as private (or as open) as it was.
 */
class UpdateNoteRequest extends FormRequest
{
    use ChecksTicketRecord;

    public function authorize(): bool
    {
        $this->checkTicketRecord();

        abort_unless(
            app(NoteService::class)->isOnTicket($this->route('note'), $this->route('ticket')),
            404,
        );

        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string'],
            'is_private' => ['sometimes', 'boolean'],
            // Photos to add, on top of the ones it already carries.
            'files' => ['nullable', 'array'],
            'files.*' => ['file', 'max:10240'],
            // Photos to take off. Soft-deleted, so the revision that names
            // them still reads back.
            'remove_attachment_ids' => ['nullable', 'array'],
            'remove_attachment_ids.*' => ['integer', 'distinct'],
        ];
    }
}
