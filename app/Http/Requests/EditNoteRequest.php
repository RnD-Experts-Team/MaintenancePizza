<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ChecksTicketRecord;
use App\Models\Note;
use App\Services\NoteService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * `POST notes/{note}/edit` (the MOS, any note) and
 * `POST [stores/{store}/]tickets/{ticket}/notes/{note}/edit` (whoever may add
 * notes on the ticket): the note's new text. On a ticket URL the note must be
 * on that ticket (404), and a private note is the MOS's: edit it through
 * `notes/{note}/edit` (403 here).
 */
class EditNoteRequest extends FormRequest
{
    use ChecksTicketRecord;

    public function authorize(): bool
    {
        $ticket = $this->route('ticket');
        if ($ticket !== null) {
            $this->checkTicketRecord();
            /** @var Note $note */
            $note = $this->route('note');
            abort_unless(app(NoteService::class)->isOnTicket($note, $ticket), 404);
            abort_if((bool) $note->is_private, 403, 'Only the MOS can edit a private note.');
        }

        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:65000'],
        ];
    }
}
