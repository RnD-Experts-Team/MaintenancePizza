<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/** POST stores/{store}/profile {address?, photo?, remove_photo?}: only what is sent changes. */
class StoreDetailsRequest extends FormRequest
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
            'address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'photo' => ['sometimes', 'file', 'image', 'max:10240'],
            'remove_photo' => ['sometimes', 'boolean'],
        ];
    }
}
