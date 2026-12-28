<?php

namespace App\Http\Requests;

use App\Models\EquipmentType;
use App\Rules\UniqueName;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST equipment-types {name, group_id | group_name, issue_ids?} or PATCH
 * equipment-types/{type} (all optional; issue_ids replaces the list, deleted
 * catalog issues allowed since they stay linked).
 */
class EquipmentTypeRequest extends FormRequest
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
        /** @var EquipmentType|null $type */
        $type = $this->route('type');
        $sometimes = $type === null ? [] : ['sometimes'];

        return [
            'name' => [...$sometimes, 'bail', 'required', 'string', 'max:255', new UniqueName(
                'equipment_types',
                'equipment type',
                $type?->id,
                $type === null ? ['deleted_at' => null] : [],
            )],
            'group_id' => [...$sometimes, 'nullable', ...($type === null ? ['required_without:group_name'] : []), 'integer', 'exists:equipment_groups,id'],
            'group_name' => ['nullable', 'string', 'max:255'],
            'issue_ids' => ['sometimes', 'array'],
            'issue_ids.*' => ['integer', 'distinct', 'exists:issues,id'],
        ];
    }
}
