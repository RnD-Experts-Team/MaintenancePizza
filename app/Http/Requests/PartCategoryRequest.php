<?php

namespace App\Http\Requests;

use App\Rules\UniqueName;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/** Add or edit a part category. */
class PartCategoryRequest extends FormRequest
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
        $editing = $this->route('partCategory');

        return [
            'name' => [$editing ? 'sometimes' : 'required', 'required', 'string', 'max:100', new UniqueName('part_categories', 'category', $editing?->id)],
            'name_ar' => ['sometimes', 'nullable', 'string', 'max:100'],
        ];
    }
}
