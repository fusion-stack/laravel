<?php

use FusionStack\Laravel\Errors\ApiErrorCode;
use FusionStack\Laravel\Errors\ApiException;
use FusionStack\Laravel\Errors\ErrorCode;
use FusionStack\Laravel\OpenApi\Description;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

enum TestErrorCode: string implements ErrorCode
{
    case InvoiceNotFinalised = 'invoice_not_finalised';

    public function status(): int
    {
        return 409;
    }

    public function title(): string
    {
        return 'Invoice not finalised';
    }
}

beforeEach(function (): void {
    config(['api.request_id.enabled' => false]);
});

function throwing(Closure $action, string $method = 'get', string $uri = 'boom'): void
{
    Route::middleware('fusion-stack')->{$method}($uri, $action);
}

it('renders an ApiException with an application error code', function (): void {
    throwing(fn () => throw new ApiException(
        TestErrorCode::InvoiceNotFinalised,
        'Finalise the invoice before emailing it.',
        pointer: '/data/relationships/invoice',
        meta: ['invoice_id' => '42'],
        links: ['about' => 'https://example.test/errors/invoice_not_finalised'],
        headers: ['X-Extra' => 'yes'],
    ));

    $response = $this->getJson('boom')->assertStatus(409)->assertHeader('X-Extra', 'yes');

    expect($response->headers->get('Content-Type'))->toBe('application/vnd.api+json')
        ->and($response->json())->toBe(['errors' => [[
            'status' => '409',
            'code' => 'invoice_not_finalised',
            'title' => 'Invoice not finalised',
            'detail' => 'Finalise the invoice before emailing it.',
            'source' => ['pointer' => '/data/relationships/invoice'],
            'links' => ['about' => 'https://example.test/errors/invoice_not_finalised'],
            'meta' => ['invoice_id' => '42'],
        ]]]);
});

it('lets an ApiException override the status and default the detail to the title', function (): void {
    throwing(fn () => throw new ApiException(TestErrorCode::InvoiceNotFinalised, status: 422));

    $this->getJson('boom')->assertStatus(422)
        ->assertExactJson(['errors' => [[
            'status' => '422',
            'code' => 'invoice_not_finalised',
            'title' => 'Invoice not finalised',
            'detail' => 'Invoice not finalised',
        ]]]);
});

it('maps validation errors to JSON pointers', function (array $headers, string $field, string $pointer): void {
    throwing(function (Request $request) use ($field) {
        $request->validate([$field => 'required']);
    }, 'post');

    $response = $this->postJson('boom', [], $headers)->assertStatus(422);

    expect($response->json('errors'))->toHaveCount(1)
        ->and($response->json('errors.0'))->toMatchArray([
            'status' => '422',
            'code' => 'validation_failed',
            'title' => 'Validation failed',
            'source' => ['pointer' => $pointer],
        ]);
})->with([
    'attribute in a JSON:API document' => [['Content-Type' => 'application/vnd.api+json'], 'email', '/data/attributes/email'],
    'full path in a JSON:API document' => [['Content-Type' => 'application/vnd.api+json'], 'data.relationships.customer.data.id', '/data/relationships/customer/data/id'],
    'plain JSON body' => [[], 'address.line_1', '/address/line_1'],
    'escaped segment' => [[], 'a/b~c', '/a~1b~0c'],
]);

it('returns one error per validation message', function (): void {
    throwing(function (Request $request) {
        $request->validate(['email' => 'required', 'name' => 'required']);
    }, 'post');

    $this->postJson('boom', [])->assertStatus(422)
        ->assertJsonCount(2, 'errors')
        ->assertJsonPath('errors.0.detail', 'This field is required.')
        ->assertJsonPath('errors.1.source.pointer', '/name');
});

it('points validation errors on query parameters at the parameter', function (): void {
    throwing(function (Request $request) {
        $request->validate(['filter.status' => 'in:paid']);
    });

    $this->getJson('boom?filter[status]=lost')->assertStatus(422)
        ->assertJsonPath('errors.0.source', ['parameter' => 'filter[status]']);
});

it('maps Laravel exceptions to error codes', function (Closure $action, int $status, string $code, string $detail): void {
    throwing($action);

    $this->getJson('boom')->assertStatus($status)
        ->assertJsonPath('errors.0.status', (string) $status)
        ->assertJsonPath('errors.0.code', $code)
        ->assertJsonPath('errors.0.detail', $detail);
})->with([
    'authentication' => [fn () => throw new AuthenticationException, 401, 'unauthenticated', 'Unauthenticated.'],
    'authorisation' => [fn () => throw new AuthorizationException('Not your invoice.'), 403, 'forbidden', 'Not your invoice.'],
    'model not found' => [fn () => throw (new ModelNotFoundException)->setModel(Model::class, [7]), 404, 'not_found', 'The requested resource could not be found.'],
    'abort' => [fn () => abort(409, 'Order already shipped.'), 409, 'conflict', 'Order already shipped.'],
    'abort without message' => [fn () => abort(418), 418, 'http_error', "I'm a teapot"],
    'service unavailable' => [fn () => abort(503), 503, 'service_unavailable', 'Service Unavailable'],
]);

it('renders unknown routes as not_found', function (): void {
    $this->getJson('nowhere')->assertNotFound()->assertJsonPath('errors.0.code', 'not_found');
});

it('renders method_not_allowed with the Allow header', function (): void {
    throwing(fn () => 'ok');

    $response = $this->deleteJson('boom')->assertStatus(405)->assertJsonPath('errors.0.code', 'method_not_allowed');

    expect($response->headers->get('Allow'))->toBe('GET, HEAD');
});

it('renders throttling as rate_limited with Retry-After', function (): void {
    Route::middleware(['fusion-stack', 'throttle:1,1'])->get('limited', fn () => 'ok');

    $this->getJson('limited')->assertOk();
    $this->getJson('limited')->assertStatus(429)
        ->assertJsonPath('errors.0.code', 'rate_limited')
        ->assertHeader('Retry-After');
});

it('hides unexpected exception details outside the local environment', function (): void {
    throwing(fn () => throw new RuntimeException('Database password is hunter2'));

    $response = $this->getJson('boom')->assertStatus(500);

    expect($response->getContent())->not->toContain('hunter2')
        ->and($response->json('errors.0'))->toBe([
            'status' => '500',
            'code' => 'server_error',
            'title' => 'Internal Server Error',
            'detail' => 'An unexpected error occurred.',
        ]);
});

it('includes debug details in the local environment', function (): void {
    $this->app->detectEnvironment(fn () => 'local');
    throwing(fn () => throw new RuntimeException('Exploded'));

    $this->getJson('boom')->assertStatus(500)
        ->assertJsonPath('errors.0.detail', 'An unexpected error occurred.')
        ->assertJsonPath('errors.0.meta.debug.exception', RuntimeException::class)
        ->assertJsonPath('errors.0.meta.debug.message', 'Exploded');
});

it('leaves HttpResponseException responses alone', function (): void {
    throwing(fn () => throw new HttpResponseException(response('custom', 418)));

    $this->getJson('boom')->assertStatus(418)->assertContent('custom');
});

it('only renders requests matching the configured paths', function (): void {
    config(['api.errors.paths' => ['v1/*']]);
    throwing(fn () => abort(409, 'Clash'), uri: 'v1/boom');
    Route::get('web/boom', fn () => abort(409, 'Clash'));

    $this->getJson('v1/boom')->assertJsonPath('errors.0.code', 'conflict');
    $this->getJson('web/boom')->assertStatus(409)->assertJsonMissingPath('errors')->assertJsonPath('message', 'Clash');
});

it('leaves field names out of validation messages', function (array $rules, array $body, array $attributes, string $detail): void {
    throwing(function (Request $request) use ($rules, $attributes) {
        $request->validate($rules, [], $attributes);
    }, 'post');

    $this->postJson('boom', $body)->assertStatus(422)->assertJsonPath('errors.0.detail', $detail);
})->with([
    'nested JSON:API field' => [['data.attributes.full_name' => 'required'], [], [], 'This field is required.'],
    'rule without "field"' => [['email' => 'email'], ['email' => 'nope'], [], 'This field must be a valid email address.'],
    'rule with a parameter' => [['name' => 'min:3'], ['name' => 'ab'], [], 'This field must be at least 3 characters.'],
    'custom attribute name' => [['email' => 'required'], [], ['email' => 'email address'], 'This field is required.'],
    '"the selected" rule, nested field' => [['data.attributes.status' => 'in:active,archived'], ['data' => ['attributes' => ['status' => 'done']]], [], 'This field is invalid.'],
]);

it('sends the error codes, statuses, titles, descriptions and fallbacks of the shared error table', function (): void {
    $table = json_decode((string) file_get_contents(__DIR__.'/../../resources/error-codes.json'), true, flags: JSON_THROW_ON_ERROR);

    // Descriptions are #[Description] attributes in PHP, for the OpenAPI document; the table keeps
    // them too, for packages without attributes.
    expect(array_map(fn (ApiErrorCode $code): array => ['code' => $code->value, 'status' => $code->status(), 'title' => $code->title(), 'description' => Description::of($code)], ApiErrorCode::cases()))
        ->toBe($table['codes']);

    foreach ([400, 401, 403, 404, 405, 409, 410, 418, 422, 429, 500, 502, 503] as $status) {
        $expected = $table['fallbacks'][(string) $status] ?? ($status >= 500 ? $table['fallbacks']['server'] : $table['fallbacks']['default']);
        expect(ApiErrorCode::forStatus($status)->value)->toBe($expected, "status {$status}");
    }
});
