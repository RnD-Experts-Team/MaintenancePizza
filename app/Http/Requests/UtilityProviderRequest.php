<?php

namespace App\Http\Requests;

use App\Models\UtilityProvider;
use App\Rules\UniqueName;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST utility-providers {utility, name} or PATCH utility-providers/{provider}
 * {name}. Unique within the utility; adding a deleted name brings it back, so
 * only live rows clash on create.
 */
class UtilityProviderRequest extends FormRequest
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
        /** @var UtilityProvider|null $provider */
        $provider = $this->route('provider');

        $where = $provider !== null
            ? ['utility' => $provider->utility]
            : ['utility' => (string) $this->input('utility'), 'deleted_at' => null];

        return [
            ...($provider === null ? ['utility' => ['bail', 'required', 'string', Rule::exists('utilities', 'code')->whereNull('deleted_at')]] : []),
            'name' => ['bail', 'required', 'string', 'max:255', new UniqueName('utility_providers', 'provider', $provider?->id, $where)],
        ];
    }
}
