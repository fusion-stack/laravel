<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Tests\Fixtures;

use FusionStack\Laravel\Versioning\RequestContext;
use FusionStack\Laravel\Versioning\ResponseContext;
use FusionStack\Laravel\Versioning\VersionChange;

/**
 * One link in a chain of renames, for the benchmark: registered for several versions, each
 * renames the items' `step_N` attribute to `step_{N-1}` going back, and back up for requests.
 */
final class RenameChainStep extends VersionChange
{
    public string $description = 'items.step_N renamed to step_N+1';

    public array $resources = ['items'];

    public function transformRequest(array $payload, RequestContext $context): array
    {
        $step = self::step($payload);

        return $step === null ? $payload : $this->renameAttribute($payload, "step_{$step}", 'step_'.($step + 1));
    }

    public function transformResponse(array $document, ResponseContext $context): array
    {
        $step = self::step($document);

        return $step === null ? $document : $this->renameAttribute($document, "step_{$step}", 'step_'.($step - 1));
    }

    /**
     * @param  array<array-key, mixed>  $document
     */
    private static function step(array $document): ?int
    {
        $data = $document['data'] ?? null;
        $resource = is_array($data) && array_is_list($data) ? ($data[0] ?? null) : $data;
        $attributes = is_array($resource) && is_array($resource['attributes'] ?? null) ? $resource['attributes'] : [];

        foreach (array_keys($attributes) as $key) {
            if (preg_match('/\Astep_(\d+)\z/', (string) $key, $match) === 1) {
                return (int) $match[1];
            }
        }

        return null;
    }
}
