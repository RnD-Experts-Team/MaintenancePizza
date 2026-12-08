<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * `POST …/issues/{ticketIssue}/inspections/{inspection}/edit`: the fee, and
 * once it is done what it found. Only the fields sent change. The old version
 * is kept; its booking, approvals and payment lines follow the new one.
 */
class IssueInspectionEditRequest extends FormRequest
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
            'inspection_fee' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'findings' => ['sometimes', 'required', 'string', 'max:10000'],
            'recommended_repair' => ['nullable', 'string', 'max:10000'],
            'parts_needed' => ['nullable', 'string', 'max:10000'],
            'estimated_cost' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
        ];
    }
}
