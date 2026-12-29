<?php

namespace App\Http\Requests;

use App\Enums\EquipmentStatus;
use App\Models\EquipmentUnit;
use App\Services\StoreEquipmentService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST stores/{store}/equipment, or PATCH stores/{store}/equipment/{unit}
 * (every field optional; only where the unit is now). Model and serial numbers
 * are strings, kept as typed. `details` are the extra fields of its type: one
 * it has (field_id), or a name, which gives every unit of the type that field.
 */
class EquipmentUnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        $unit = $this->route('unit');
        if ($unit !== null) {
            app(StoreEquipmentService::class)->assertAt($this->route('store'), $unit);
        }

        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var EquipmentUnit|null $unit */
        $unit = $this->route('unit');
        $sometimes = $unit === null ? [] : ['sometimes'];
        $text = ['sometimes', 'nullable', 'string', 'max:255'];

        // "replaced" is what the replace action sets: a new unit cannot start
        // there; an edit may only send it back unchanged (the service checks).
        $status = Rule::enum(EquipmentStatus::class);
        if ($unit === null) {
            $status = $status->except(EquipmentStatus::Replaced);
        }

        // A type is free to keep what it has, deleted or not; a new one must be live.
        $type = Rule::exists('equipment_types', 'id')->where(
            fn ($q) => $q->where(fn ($w) => $w->whereNull('deleted_at')->orWhere('id', $unit?->equipment_type_id))
        );

        return [
            'equipment_type_id' => [...$sometimes, 'required', 'integer', $type],
            'name' => [...$sometimes, 'required', 'string', 'max:255'],
            'manufacturer' => $text,
            'model_number' => $text,
            'serial_number' => $text,
            'location_in_store' => $text,
            'installed_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'warranty_until' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'status' => ['sometimes', 'nullable', $status],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'details' => ['sometimes', 'array'],
            'details.*.field_id' => ['nullable', 'integer', 'distinct', Rule::exists('equipment_type_fields', 'id')
                ->where('equipment_type_id', $this->input('equipment_type_id', $unit?->equipment_type_id))->whereNull('deleted_at')],
            'details.*.name' => ['required_without:details.*.field_id', 'nullable', 'string', 'max:255', 'distinct:ignore_case'],
            'details.*.value' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
