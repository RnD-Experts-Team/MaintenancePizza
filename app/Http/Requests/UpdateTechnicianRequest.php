<?php

namespace App\Http\Requests;

use App\Rules\UniqueName;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Edit a technician in place -- name, phone, category, coverage. Before this a
 * technician could not be changed after creation at all; moving one to a
 * different category meant deleting and recreating them.
 */
class UpdateTechnicianRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255', new UniqueName('technicians', 'technician', $this->route('technician')?->id)],
            'phone' => ['sometimes', ...StoreTechnicianRequest::PHONE_RULES],
            'contact_person' => ['sometimes', 'nullable', 'string', 'max:255'],
            'hourly_rate' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000'],
            'emergency_available' => ['sometimes', 'boolean'],
            'emergency_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'category_id' => ['sometimes', 'nullable', 'integer', 'exists:categories,id'],
            // Where they are based, the stores they can cover, and notes about
            // it. Coverage is the whole list, replaced on every save.
            'location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'coverage_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'coverage_stores' => ['sometimes', 'array', 'max:500'],
            'coverage_stores.*' => ['string', 'distinct', 'exists:stores,store_number'],
            // The dashboard account they sign in with; null takes it off.
            'account_email' => ['sometimes', 'nullable', 'email', 'max:255'],
        ];
    }
}
