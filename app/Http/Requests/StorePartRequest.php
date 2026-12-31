<?php

namespace App\Http\Requests;

use App\Models\Part;
use App\Rules\UniqueName;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePartRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:255', new UniqueName('parts', 'part')],
            'name_ar' => ['nullable', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:32', Rule::unique('parts', 'code')],
            'part_category_id' => ['nullable', 'integer', 'exists:part_categories,id'],
            'condition' => ['nullable', Rule::in(Part::CONDITIONS)],
            'description' => ['nullable', 'string', 'max:5000'],
            'brand' => ['nullable', 'string', 'max:255'],
            'model' => ['nullable', 'string', 'max:255'],
            'part_number' => ['nullable', 'string', 'max:255'],
            'unit' => ['string', Rule::in(Part::UNITS)],
            'track_serials' => ['boolean'],
            // What is on the shelf already: counted in as opening stock with the
            // part. A serial-tracked part names its pieces on a movement instead.
            'opening' => ['nullable', 'array', Rule::prohibitedIf($this->boolean('track_serials'))],
            'opening.storage_location_id' => ['required_with:opening', 'integer', Rule::exists('storage_locations', 'id')->whereNull('deleted_at')],
            'opening.quantity' => ['required_with:opening', 'numeric', 'gt:0', 'decimal:0,2'],
            'opening.place_value_ids' => ['array'],
            'opening.place_value_ids.*' => ['integer', 'exists:storage_place_values,id'],
        ];
    }
}
