<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * `POST technician-purchases/{technicianPurchase}/edit`: the purchase as it
 * should have been recorded (same body as create; the technician and when it
 * was bought stay unless sent). The old version is kept.
 */
class TechnicianPurchaseEditRequest extends FormRequest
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
            ...PublicTripPurchaseRequest::purchaseRules(),
            'technician_id' => ['sometimes', 'required', 'integer', Rule::exists('technicians', 'id')->whereNull('deleted_at')],
            'bought_at' => ['nullable', 'date'],
        ];
    }
}
