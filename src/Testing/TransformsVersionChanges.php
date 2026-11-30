<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Testing;

use FusionStack\Laravel\Versioning\ApiVersion;
use FusionStack\Laravel\Versioning\RequestContext;
use FusionStack\Laravel\Versioning\ResponseContext;
use FusionStack\Laravel\Versioning\VersionChange;
use Illuminate\Http\Request;
use PHPUnit\Framework\Assert as PHPUnit;

/**
 * Runs one version change's transforms on their own, without routes or the rest of the
 * version history. The change's $resources and route scoping are not applied: the change sees
 * every payload it is given. VersionChangeTestCase uses it; use it directly in a Pest file
 * whose directory already extends another test case.
 */
trait TransformsVersionChanges
{
    /**
     * An older client's request body, migrated to the shape after the change.
     *
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    protected function upgradeRequest(VersionChange $change, array $payload, ?Request $request = null, string $version = '2000-01-01'): array
    {
        return $change->transformRequest($payload, new RequestContext($request ?? Request::create('/'), ApiVersion::fromString($version)));
    }

    /**
     * A latest-shape response document, migrated back to the shape before the change.
     *
     * @param  array<array-key, mixed>  $document
     * @return array<array-key, mixed>
     */
    protected function downgradeResponse(VersionChange $change, array $document, int $status = 200, ?Request $request = null, string $version = '2000-01-01'): array
    {
        return $change->transformResponse($document, new ResponseContext($request ?? Request::create('/'), ApiVersion::fromString($version), $status));
    }

    /**
     * Downgrading $document and upgrading the result gives $document back, so old clients can
     * send what they receive. Not for changes that drop data, such as a removed attribute.
     *
     * @param  array<array-key, mixed>  $document
     * @return array<array-key, mixed> The downgraded document, for further assertions.
     */
    protected function assertRoundTrip(VersionChange $change, array $document): array
    {
        $old = $this->downgradeResponse($change, $document);

        // Compared by value: JSON object key order carries no meaning.
        PHPUnit::assertEquals($document, $this->upgradeRequest($change, $old), 'Upgrading the downgraded document does not give it back.');

        return $old;
    }
}
