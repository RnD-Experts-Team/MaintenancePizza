<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ChecksTicketRecord;
use App\Models\Attachment;
use App\Models\Note;
use App\Services\NoteService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * `POST attachments/{attachment}/edit` (the MOS, any file) and
 * `POST [stores/{store}/]tickets/{ticket}/attachments/{attachment}/edit`
 * (whoever may add files on the ticket): the file that replaces it. On a
 * ticket URL the file must be on that ticket (404); a file on a private note
 * is the MOS's (403 here).
 */
class ReplaceAttachmentRequest extends FormRequest
{
    use ChecksTicketRecord;

    public function authorize(): bool
    {
        $ticket = $this->route('ticket');
        if ($ticket !== null) {
            $this->checkTicketRecord();
            /** @var Attachment $attachment */
            $attachment = $this->route('attachment');
            abort_unless(app(NoteService::class)->attachmentIsOnTicket($attachment, $ticket), 404);
            $onPrivateNote = $attachment->attachable_type === (new Note())->getMorphClass()
                && Note::query()->whereKey($attachment->attachable_id)->where('is_private', true)->exists();
            abort_if($onPrivateNote, 403, 'Only the MOS can change a file on a private note.');
        }

        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'max:10240'],
        ];
    }
}
