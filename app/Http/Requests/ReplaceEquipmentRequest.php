<?php

namespace App\Http\Requests;

use App\Services\StoreEquipmentService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/** POST stores/{store}/equipment/{unit}/replace {date}. */
class ReplaceEquipmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        app(StoreEquipmentService::class)->assertAt($this->route('store'), $this->route('unit'));

        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ];
    }
}
