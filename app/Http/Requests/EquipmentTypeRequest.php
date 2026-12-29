<?php

namespace App\Http\Requests;

use App\Models\EquipmentType;
use App\Rules\UniqueName;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST equipment-types {name, group_id | group_name, issue_ids?} or PATCH
 * equipment-types/{type} (all optional; issue_ids replaces the list, deleted
 * catalog issues allowed since they stay linked; fields replaces the list, an
 * item with its id keeps that field).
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
            'group_id' => [...$sometimes, 'nullable', ...($type === null ? ['required_without:group_name'] : []), 'integer', Rule::exists('equipment_groups', 'id')->whereNull('deleted_at')],
            'group_name' => ['nullable', 'string', 'max:255'],
            'issue_ids' => ['sometimes', 'array'],
            'issue_ids.*' => ['integer', 'distinct', 'exists:issues,id'],
            'fields' => ['sometimes', 'array'],
            'fields.*.id' => ['nullable', 'integer', 'distinct', Rule::exists('equipment_type_fields', 'id')->where('equipment_type_id', $type?->id)->whereNull('deleted_at')],
            'fields.*.name' => ['required', 'string', 'max:255', 'distinct:ignore_case'],
        ];
    }
}
