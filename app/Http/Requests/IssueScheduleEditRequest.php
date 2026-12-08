<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * `POST …/issues/{ticketIssue}/schedules/{assignment}/edit`: the booking as it
 * should have been made (technician, day, hours, expected completion). The old
 * booking is kept, marked mistaken; no reschedule is written.
 */
class IssueScheduleEditRequest extends FormRequest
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
            'technician_id' => ['sometimes', 'required', 'integer', Rule::exists('technicians', 'id')->whereNull('deleted_at')],
            'date' => ['required', 'date'],
            'time' => ['nullable', 'date_format:H:i', 'required_with:time_to'],
            'time_to' => ['nullable', 'date_format:H:i', 'after:time'],
            'expected_completion_date' => ['nullable', 'date', 'after_or_equal:date'],
        ];
    }
}
