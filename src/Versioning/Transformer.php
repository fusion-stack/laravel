<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Versioning;

use Closure;
use Illuminate\Http\Request;
use stdClass;
use Throwable;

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
        foreach ($this->changes($context->request, $context->version, Document::types($payload)) as $change) {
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

        $changes = array_reverse($this->changes($context->request, $context->version, $types));

        foreach ($changes as $change) {
            $document = $change->transformResponse($document, $context);
        }

        return $document;
    }

    /**
     * The latest version's names for a resource type and, optionally, one of its attributes or
     * relationships, given the names the pinned version uses. Query parameters name fields, such
     * as `fields[customers]=name` or `sort=-name`, so they migrate with the same changes as bodies.
     *
     * @return array{string, string|null} The type and the field.
     */
    public function upgradeName(RequestContext $context, string $type, ?string $field = null): array
    {
        $route = $context->request->route()?->getName();

        foreach ($this->classes($context->request, $context->version) as $class) {
            $change = new $class;

            if ($change->appliesTo([$type], $route)) {
                [$type, $field] = self::probe(fn (array $document): array => $change->transformRequest($document, $context), $type, $field);
            }
        }

        return [$type, $field];
    }

    /**
     * The pinned version's names for a resource type and, optionally, one of its attributes or
     * relationships, given the latest version's names. The reverse of upgradeName(), for naming
     * fields in errors the way the client knows them.
     *
     * @return array{string, string|null} The type and the field.
     */
    public function downgradeName(ResponseContext $context, string $type, ?string $field = null): array
    {
        $route = $context->request->route()?->getName();

        foreach (array_reverse($this->classes($context->request, $context->version)) as $class) {
            $change = new $class;

            if ($change->appliesTo([$type], $route)) {
                [$type, $field] = self::probe(fn (array $document): array => $change->transformResponse($document, $context), $type, $field);
            }
        }

        return [$type, $field];
    }

    /**
     * Run a change over a document holding one resource of the type, whose attribute and
     * relationship named $field hold markers, and read the names the markers end up under. A
     * field the change removes, or a change that fails on the probe, leaves the names as they are.
     *
     * @param  Closure(array<array-key, mixed>): array<array-key, mixed>  $transform
     * @return array{string, string|null}
     */
    private static function probe(Closure $transform, string $type, ?string $field): array
    {
        $attribute = new stdClass;
        $relationship = new stdClass;
        $resource = ['type' => $type];

        if ($field !== null) {
            $resource['attributes'] = [$field => $attribute];
            $resource['relationships'] = [$field => ['data' => $relationship]];
        }

        try {
            $data = $transform(['data' => $resource])['data'] ?? null;
        } catch (Throwable) {
            return [$type, $field];
        }

        if (! is_array($data)) {
            return [$type, $field];
        }

        $type = is_string($data['type'] ?? null) ? $data['type'] : $type;

        if ($field !== null) {
            $paths = [
                is_array($data['attributes'] ?? null) ? Document::find($data['attributes'], $attribute) : null,
                is_array($data['relationships'] ?? null) ? array_slice(Document::find($data['relationships'], $relationship) ?? [], 0, 1) : null,
            ];
            // Whichever marker moved: a field is an attribute or a relationship, not both.
            $moved = array_find($paths, fn (?array $path): bool => $path !== null && $path !== [] && $path !== [$field]);
            $field = $moved === null ? $field : implode('.', $moved);
        }

        return [$type, $field];
    }

    /**
     * The changes newer than the version. A frozen legacy action already speaks the shape from
     * before the version that froze it, so that version's changes and newer ones are skipped.
     *
     * @return list<class-string<VersionChange>>
     */
    private function classes(Request $request, ApiVersion $version): array
    {
        $legacy = $request->attributes->get(LegacyAction::class);

        return $this->registry->changesAfter($version, $legacy instanceof LegacyAction ? $legacy->frozenBefore : null);
    }

    /**
     * @param  list<string>  $types
     * @return list<VersionChange>
     */
    private function changes(Request $request, ApiVersion $version, array $types): array
    {
        $classes = $this->classes($request, $version);
        $routeName = $request->route()?->getName();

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
