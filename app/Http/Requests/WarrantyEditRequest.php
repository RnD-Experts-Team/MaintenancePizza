<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ChecksTicketRecord;
use Illuminate\Foundation\Http\FormRequest;

/**
 * `POST [stores/{store}/]tickets/{ticket}/warranties/{warranty}/edit`: what the
 * warranty covers and until when. The warranty must be on the ticket (404).
 */
class WarrantyEditRequest extends FormRequest
{
    use ChecksTicketRecord;

    public function authorize(): bool
    {
        $this->checkTicketRecord();

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:10000'],
            'expiry_date' => ['required', 'date'],
        ];
    }
}
