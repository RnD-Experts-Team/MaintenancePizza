<?php

namespace App\Http\Requests;

use App\Models\Utility;
use App\Rules\UniqueName;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST utilities or PATCH utilities/{utility} {name}. Adding a deleted name
 * brings it back, so only live rows clash on create.
 */
class UtilityRequest extends FormRequest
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
        /** @var Utility|null $utility */
        $utility = $this->route('utility');

        return [
            'name' => ['bail', 'required', 'string', 'max:255', new UniqueName('utilities', 'utility', $utility?->id, $utility === null ? ['deleted_at' => null] : [])],
        ];
    }
}
