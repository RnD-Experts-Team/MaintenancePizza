<?php

namespace App\Http\Requests;

use App\Models\Store;
use App\Models\StoreProvider;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PUT stores/{store}/providers/{utility} {utility_provider_id|null}: a live
 * provider of that utility, or the one the store already has (deleted or not).
 */
class SetStoreProviderRequest extends FormRequest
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
        /** @var Store $store */
        $store = $this->route('store');
        $utility = $this->route('utility')->value;
        $current = StoreProvider::query()->where('store_id', $store->id)->where('utility', $utility)->value('utility_provider_id');

        return [
            'utility_provider_id' => ['present', 'nullable', 'integer', Rule::exists('utility_providers', 'id')->where(
                fn ($q) => $q->where('utility', $utility)->where(fn ($w) => $w->whereNull('deleted_at')->orWhere('id', $current))
            )],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['utility_provider_id.exists' => 'Pick a provider of this utility.'];
    }
}
