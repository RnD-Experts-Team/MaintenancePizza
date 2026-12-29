<?php

namespace App\Http\Requests;

use App\Enums\EquipmentPhotoType;
use App\Services\StoreEquipmentService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST stores/{store}/equipment/{unit}/photos {photo_type, files[]}. */
class StoreEquipmentPhotoRequest extends FormRequest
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
            'photo_type' => ['required', Rule::enum(EquipmentPhotoType::class)],
            'files' => ['required', 'array', 'min:1'],
            'files.*' => ['file', 'image', 'max:10240'],
        ];
    }
}
