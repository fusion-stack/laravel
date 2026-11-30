<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Versioning;

/**
 * Migrates request payloads up from the pinned version to the latest, and response documents
 * back down, by applying the changes of every newer version. A client pinned to the latest
 * version, or a payload no change applies to, costs nothing beyond collecting its types.
 */
final readonly class Transformer
{
    public function __construct(private VersionRegistry $registry) {}

    /**
     * Whether any change applies to clients pinned to the version, before looking at payloads.
     */
    public function hasChangesAfter(ApiVersion $version): bool
    {
        return $this->registry->changesAfter($version) !== [];
    }

    /**
     * Apply the newer versions' changes oldest first.
     *
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    public function transformRequest(array $payload, RequestContext $context): array
    {
        foreach ($this->changes($context->version, Document::types($payload), $context->request->route()?->getName()) as $change) {
            $payload = $change->transformRequest($payload, $context);
        }

        return $payload;
    }

    /**
     * Apply the newer versions' changes newest first.
     *
     * @param  array<array-key, mixed>  $document
     * @return array<array-key, mixed>
     */
    public function transformResponse(array $document, ResponseContext $context): array
    {
        // An error document has no resources, so the request body's types count too: a validation
        // error on POST /customers then gets the customers changes.
        $types = Document::types($document);

        if ($context->request->isJson()) {
            $types = array_values(array_unique([...$types, ...Document::types($context->request->json()->all())]));
        }

        $changes = array_reverse($this->changes($context->version, $types, $context->request->route()?->getName()));

        foreach ($changes as $change) {
            $document = $change->transformResponse($document, $context);
        }

        return $document;
    }

    /**
     * @param  list<string>  $types
     * @return list<VersionChange>
     */
    private function changes(ApiVersion $version, array $types, ?string $routeName): array
    {
        $classes = $this->registry->changesAfter($version);

        if ($classes === []) {
            return [];
        }

        $changes = [];

        foreach ($classes as $class) {
            $change = new $class;

            if ($change->appliesTo($types, $routeName)) {
                $changes[] = $change;
            }
        }

        return $changes;
    }
}
