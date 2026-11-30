<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Http;

use FusionStack\Laravel\Versioning\ApiVersion;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates an action endpoint's input. Write rules against the latest version's field names:
 * bodies from clients on older versions are migrated before validation, and validation errors
 * are rendered with the client's own field names.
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
}
