<?php

namespace FusionStack\Laravel\Docs;

use FusionStack\Laravel\OpenApi\Changelog;
use FusionStack\Laravel\OpenApi\Generator;
use FusionStack\Laravel\Versioning\ApiVersion;
use FusionStack\Laravel\Versioning\VersionRegistry;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The API reference: a Scalar (or Redoc) page with a version switcher, the OpenAPI document of
 * each version it offers, and the changelog. Only released versions that are not retired are
 * offered; the latest is the default, and deprecated versions show their sunset date.
 */
final readonly class DocsController
{
    private const int JSON_IN_HTML = JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR;

    public function __construct(
        private Repository $config,
        private Container $container,
        private UrlGenerator $url,
    ) {}

    public function reference(Request $request): Response
    {
        $versions = $this->versions();
        $documents = $versions === null
            ? [['title' => $this->title(), 'slug' => 'api', 'url' => $this->url->route('fusion-stack.docs.openapi'), 'default' => true]]
            : array_map(fn (array $entry): array => [
                'title' => $entry['label'],
                'slug' => self::slug((string) $entry['version']),
                'url' => $this->url->route('fusion-stack.docs.openapi', ['version' => (string) $entry['version']]),
                'default' => $entry['latest'],
            ], $versions);

        return $this->config->get('api.docs.renderer') === 'redoc'
            ? $this->redoc($request, $documents)
            : $this->scalar($documents);
    }

    public function openapi(Request $request): JsonResponse
    {
        $versions = $this->versions();
        $version = null;

        if ($versions !== null) {
            $requested = $request->query('version');
            $version = is_string($requested) ? $this->offered($versions, $requested) : $this->container->make(VersionRegistry::class)->latest;
        }

        $document = $this->container->make(Generator::class)->generate($version);

        if ($version !== null) {
            /** @var array<string, mixed> $info */
            $info = $document['info'];
            $link = '[Changelog]('.$this->url->route('fusion-stack.docs.changelog').'): what changed in each version.';
            $info['description'] = trim((is_string($info['description'] ?? null) ? $info['description'] : '')."\n\n".$link);
            $document['info'] = $info;
        }

        return new JsonResponse($document, options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function changelog(): Response
    {
        if ($this->versions() === null) {
            throw new NotFoundHttpException('The API has no versions, so it has no changelog.');
        }

        $html = Str::markdown($this->container->make(Changelog::class)->markdown(), ['html_input' => 'strip', 'allow_unsafe_links' => false]);
        $back = e($this->url->route('fusion-stack.docs.reference'));

        return $this->page("Changelog · {$this->title()}", <<<HTML
            <style>
              :root { color-scheme: light dark; --fg: #1c1326; --muted: #5f5468; --line: #efe4db; --code: #fbf6f2; --link: #c2410c; --bg: #ffffff; }
              @media (prefers-color-scheme: dark) { :root { --fg: #f6eefb; --muted: #b3a6c0; --line: #2a2035; --code: #1d1528; --link: #ff8a5c; --bg: #140e1c; } }
              html { background: var(--bg); }
              body { font: 16px/1.65 system-ui, sans-serif; color: var(--fg); max-width: 46rem; margin: 2.5rem auto; padding: 0 1.25rem; }
              h1 { letter-spacing: -0.02em; }
              h2 { margin-top: 2rem; padding-top: 1rem; border-top: 1px solid var(--line); letter-spacing: -0.01em; }
              li { color: var(--muted); }
              code { font: 0.875em ui-monospace, monospace; color: var(--fg); background: var(--code); padding: 0.1em 0.35em; border-radius: 4px; }
              a { color: var(--link); text-underline-offset: 3px; }
            </style>
            <nav><a href="{$back}">← API reference</a></nav>
            {$html}
            HTML);
    }

    /**
     * @param  list<array{title: string, slug: string, url: string, default: bool}>  $documents
     */
    private function scalar(array $documents): Response
    {
        /** @var array<string, mixed> $options */
        $options = $this->config->get('api.docs.scalar.config', []);
        // The page is the application's own, so Scalar's toolbar and AI assistant, which
        // promote Scalar's services, are off unless the application turns them on.
        $defaults = ['showDeveloperTools' => 'never', 'agent' => ['disabled' => true]];

        if (! array_key_exists('theme', $options) && ! array_key_exists('customCss', $options)) {
            $defaults += ['theme' => 'none', 'customCss' => (string) file_get_contents(dirname(__DIR__, 2).'/resources/docs/scalar.css')];
        }

        $configuration = json_encode([...$defaults, ...$options, 'sources' => $documents, 'metaData' => ['title' => $this->title()]], self::JSON_IN_HTML);

        return $this->page($this->title(), <<<HTML
            <div id="app"></div>
            {$this->script('scalar')}
            <script>Scalar.createApiReference('#app', {$configuration})</script>
            HTML);
    }

    /**
     * Redoc shows one document, so a select reloads the page with another version.
     *
     * @param  list<array{title: string, slug: string, url: string, default: bool}>  $documents
     */
    private function redoc(Request $request, array $documents): Response
    {
        $requested = $request->query('version');
        $selected = collect($documents)->firstWhere('slug', is_string($requested) ? self::slug($requested) : null)
            ?? collect($documents)->firstWhere('default', true)
            ?? $documents[0];
        $options = implode('', array_map(fn (array $document): string => sprintf(
            '<option value="%s"%s>%s</option>',
            e($document['slug']),
            $document === $selected ? ' selected' : '',
            e($document['title']),
        ), $documents));
        $switcher = $this->versions() === null ? '' : <<<HTML
            <label>Version <select onchange="location.search = '?version=' + encodeURIComponent(this.value)">{$options}</select></label>
            <a href="{$this->escapedRoute('fusion-stack.docs.changelog')}">Changelog</a>
            HTML;
        $url = json_encode($selected['url'], self::JSON_IN_HTML);

        return $this->page($this->title(), <<<HTML
            <style>
              body { margin: 0; }
              header { display: flex; gap: 1.25rem; align-items: center; padding: 0.6rem 1.25rem; border-bottom: 1px solid #efe4db; font: 14px system-ui, sans-serif; color: #1c1326; }
              header a { color: #c2410c; }
              header strong { margin-right: auto; }
            </style>
            <header><strong>{$this->escapedTitle()}</strong>{$switcher}</header>
            <div id="redoc"></div>
            {$this->script('redoc')}
            <script>Redoc.init({$url}, {}, document.getElementById('redoc'))</script>
            HTML);
    }

    /**
     * The element that loads a renderer's script. The page runs whatever the URL serves, so with
     * an `integrity` hash the browser refuses a file that is not the one the hash was made from.
     */
    private function script(string $renderer): string
    {
        $url = e($this->config->string("api.docs.{$renderer}.url"));
        $integrity = $this->config->get("api.docs.{$renderer}.integrity");

        return is_string($integrity) && $integrity !== ''
            ? sprintf('<script src="%s" integrity="%s" crossorigin="anonymous"></script>', $url, e($integrity))
            : sprintf('<script src="%s"></script>', $url);
    }

    /**
     * The versions the docs offer, newest first, or null while versioning is off.
     *
     * @return list<array{version: ApiVersion, label: string, latest: bool}>|null
     */
    private function versions(): ?array
    {
        if (! $this->config->get('api.versions.enabled') || $this->config->get('api.versions.latest') === null) {
            return null;
        }

        $registry = $this->container->make(VersionRegistry::class);
        $versions = [];

        foreach ($registry->history() as ['version' => $version]) {
            if ($registry->isUnreleased($version) || $registry->isRetired($version)) {
                continue;
            }

            $deprecation = $registry->deprecation($version);
            // Short enough for Scalar's switcher, which truncates longer labels.
            $note = match (true) {
                $version == $registry->latest => 'latest',
                $deprecation?->sunset !== null => 'sunset '.$deprecation->sunset->format('Y-m-d'),
                $deprecation !== null => 'deprecated',
                default => null,
            };

            $versions[] = [
                'version' => $version,
                'label' => (string) $version.($note === null ? '' : " ({$note})"),
                'latest' => $version == $registry->latest,
            ];
        }

        return $versions;
    }

    /**
     * @param  list<array{version: ApiVersion, label: string, latest: bool}>  $versions
     */
    private function offered(array $versions, string $requested): ApiVersion
    {
        $parsed = ApiVersion::parse($requested);
        $version = $parsed === null ? null : $this->container->make(VersionRegistry::class)->find($parsed);

        foreach ($versions as $entry) {
            if ($version !== null && $entry['version'] == $version) {
                return $version;
            }
        }

        throw new NotFoundHttpException("The docs do not offer API version [{$requested}].");
    }

    /** `2026-11-30.atlas` as `2026-11-30-atlas`, for Scalar's URLs and the Redoc select. */
    private static function slug(string $version): string
    {
        return Str::slug(str_replace('.', '-', $version));
    }

    private function title(): string
    {
        $title = $this->config->get('api.openapi.title') ?? $this->config->get('app.name');

        return is_string($title) && $title !== '' ? $title : 'API reference';
    }

    private function escapedTitle(): string
    {
        return e($this->title());
    }

    private function escapedRoute(string $name): string
    {
        return e($this->url->route($name));
    }

    private function page(string $title, string $body): Response
    {
        $title = e($title);

        return new Response(<<<HTML
            <!doctype html>
            <html lang="en">
            <head>
              <meta charset="utf-8">
              <meta name="viewport" content="width=device-width, initial-scale=1">
              <title>{$title}</title>
            </head>
            <body>
            {$body}
            </body>
            </html>
            HTML, headers: ['Content-Type' => 'text/html; charset=utf-8']);
    }
}
