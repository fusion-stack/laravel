<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Versioning;

use FusionStack\Laravel\Errors\ApiErrorCode;
use FusionStack\Laravel\Errors\ApiException;
use Illuminate\Http\Request;

final readonly class VersionResolver
{
    public const string HEADER = 'Api-Version';

    public function __construct(
        private VersionRegistry $registry,
        private ?string $upgradeGuideUrl = null,
    ) {}

    /**
     * Resolve the version a request is pinned to: the `Api-Version` header when present, otherwise
     * the default version.
     *
     * @throws ApiException When the header names an unknown or retired version.
     */
    public function resolve(Request $request): ApiVersion
    {
        $header = trim((string) $request->headers->get(self::HEADER));

        if ($header === '') {
            return $this->registry->default;
        }

        $requested = ApiVersion::parse($header);
        $version = $requested === null ? null : $this->registry->find($requested);

        if ($version === null) {
            throw new ApiException(
                ApiErrorCode::InvalidApiVersion,
                "[{$header}] is not a version of this API. The latest version is {$this->registry->latest}.",
                meta: ['latest_version' => (string) $this->registry->latest],
            );
        }

        if ($this->registry->isRetired($version)) {
            throw new ApiException(
                ApiErrorCode::ApiVersionRetired,
                "API version {$version} has been retired. Upgrade to {$this->registry->latest}.",
                meta: ['latest_version' => (string) $this->registry->latest],
                links: $this->upgradeGuideUrl === null ? [] : ['about' => $this->upgradeGuideUrl],
            );
        }

        return $version;
    }
}
