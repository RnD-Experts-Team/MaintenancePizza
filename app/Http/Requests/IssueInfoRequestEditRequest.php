<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * `POST …/issues/{ticketIssue}/info-requests/{infoRequest}/edit`: the question,
 * and the answer (only once it has one). The old version is kept.
 */
class IssueInfoRequestEditRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'question' => ['required', 'string', 'max:10000'],
            'answer' => ['nullable', 'string', 'max:10000'],
            'answered_by_name' => ['nullable', 'string', 'max:120'],
        ];
    }
}
