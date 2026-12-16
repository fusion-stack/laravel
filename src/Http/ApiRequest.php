<?php

namespace FusionStack\Laravel\Http;

use FusionStack\Laravel\Versioning\ApiVersion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;

/**
 * Validates an action endpoint's input. Write rules against the latest version's field names:
 * bodies from clients on older versions are migrated before validation, and validation errors
 * are rendered with the client's own field names.
 *
 * On a GET or HEAD endpoint the rules describe query parameters, and the API reference documents
 * them as such. A list arrives comma-separated, as `types=products,customers`, so a field whose
 * rules include `array` is split into a list before validation.
 */
abstract class ApiRequest extends FormRequest
{
    /**
     * The version the client is pinned to, or null when versioning is off.
     */
    public function version(): ?ApiVersion
    {
        $version = $this->attributes->get(ApiVersion::class);

        return $version instanceof ApiVersion ? $version : null;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function validationData(): array
    {
        $data = parent::validationData();

        if (! $this->isMethod('GET') && ! $this->isMethod('HEAD')) {
            return $data;
        }

        foreach ($this->validationRules() as $field => $rules) {
            $rules = is_string($rules) ? explode('|', $rules) : (is_array($rules) ? $rules : []);
            $value = is_string($field) && ! str_contains($field, '*') ? Arr::get($data, $field) : null;

            if (is_string($value) && in_array('array', $rules, true)) {
                Arr::set($data, $field, $value === '' ? [] : explode(',', $value));
            }
        }

        return $data;
    }
}
