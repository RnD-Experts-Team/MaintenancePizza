<?php

namespace App\Http\Requests;

use App\Services\StoreEquipmentService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST stores/{store}/equipment/{unit}/move {store, date}: `store` is the number, a name pizzasys checks access on. */
class MoveEquipmentRequest extends FormRequest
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
            'store' => ['required', 'string', 'exists:stores,store_number', Rule::notIn([$this->route('store')->store_number])],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['store.not_in' => 'It is already at this store.'];
    }
}
