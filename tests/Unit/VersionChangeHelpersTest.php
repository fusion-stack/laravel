<?php

declare(strict_types=1);

use FusionStack\Laravel\Tests\Fixtures\HelperChange;

/**
 * A latest-version document: two customers in data, an order in data that must never be touched,
 * and a customer in included.
 */
function latestDocument(): array
{
    return [
        'data' => [
            [
                'type' => 'customers', 'id' => '1',
                'attributes' => ['full_name' => 'Ada', 'status' => 'active', 'address' => ['line_1' => '1 Main St', 'city' => 'Leeds'], 'email' => 'a@example.test'],
                'relationships' => ['orders' => ['data' => [['type' => 'orders', 'id' => '9']]]],
            ],
            [
                'type' => 'orders', 'id' => '9',
                'attributes' => ['full_name' => 'not a customer', 'status' => 'active', 'address' => ['line_1' => 'x', 'city' => 'y']],
                'relationships' => ['customer' => ['data' => ['type' => 'customers', 'id' => '1']]],
            ],
        ],
        'included' => [
            ['type' => 'customers', 'id' => '2', 'attributes' => ['full_name' => 'Grace', 'status' => 'inactive', 'address' => ['line_1' => '2 High St', 'city' => 'York']]],
        ],
    ];
}

it('round trips every helper with its inverse', function (Closure $down, Closure $up, Closure $check): void {
    $change = new HelperChange;
    $old = $down($change, latestDocument());

    $check($old);
    expect($old['data'][1])->toBe(latestDocument()['data'][1], 'Resources of other types are untouched')
        // Compared by value: JSON object key order carries no meaning.
        ->and($up($change, $old))->toEqual(latestDocument());
})->with([
    'renameAttribute' => [
        fn ($c, $d) => $c->renameAttribute($d, 'full_name', 'name'),
        fn ($c, $d) => $c->renameAttribute($d, 'name', 'full_name'),
        function (array $old): void {
            // Key order is kept, so the renamed attribute stays first.
            expect(array_keys($old['data'][0]['attributes']))->toBe(['name', 'status', 'address', 'email'])
                ->and($old['included'][0]['attributes']['name'])->toBe('Grace');
        },
    ],
    'removeAttribute and addAttribute' => [
        fn ($c, $d) => $c->removeAttribute($d, 'address.city'),
        fn ($c, $d) => $c->addAttribute($d, 'address.city', fn (array $attributes) => $attributes['full_name'] === 'Ada' ? 'Leeds' : 'York'),
        fn (array $old) => expect($old['data'][0]['attributes']['address'])->toBe(['line_1' => '1 Main St']),
    ],
    'moveAttribute' => [
        fn ($c, $d) => $c->moveAttribute($d, 'address.city', 'town'),
        fn ($c, $d) => $c->moveAttribute($d, 'town', 'address.city'),
        fn (array $old) => expect($old['included'][0]['attributes'])->toMatchArray(['town' => 'York', 'address' => ['line_1' => '2 High St']]),
    ],
    'mapEnumValues' => [
        fn ($c, $d) => $c->mapEnumValues($d, 'status', ['active' => 'enabled', 'inactive' => 'disabled']),
        fn ($c, $d) => $c->mapEnumValues($d, 'status', ['enabled' => 'active', 'disabled' => 'inactive']),
        fn (array $old) => expect([$old['data'][0]['attributes']['status'], $old['included'][0]['attributes']['status']])->toBe(['enabled', 'disabled']),
    ],
    'flattenAttributes and nestAttributes' => [
        fn ($c, $d) => $c->flattenAttributes($d, 'address', ['line_1' => 'address_line_1', 'city' => 'address_city']),
        fn ($c, $d) => $c->nestAttributes($d, ['address_line_1' => 'line_1', 'address_city' => 'city'], 'address'),
        fn (array $old) => expect($old['data'][0]['attributes'])->toMatchArray(['address_line_1' => '1 Main St', 'address_city' => 'Leeds'])->not->toHaveKey('address'),
    ],
    'renameRelationship' => [
        fn ($c, $d) => $c->renameRelationship($d, 'orders', 'purchases'),
        fn ($c, $d) => $c->renameRelationship($d, 'purchases', 'orders'),
        fn (array $old) => expect($old['data'][0]['relationships'])->toHaveKey('purchases')->not->toHaveKey('orders'),
    ],
]);

it('round trips renameType in resources and relationship linkage', function (): void {
    $change = new HelperChange;
    $old = $change->renameType(latestDocument(), 'customers', 'clients');

    expect($old['data'][0]['type'])->toBe('clients')
        ->and($old['included'][0]['type'])->toBe('clients')
        ->and($old['data'][1]['relationships']['customer']['data']['type'])->toBe('clients')
        ->and($old['data'][0]['relationships']['orders']['data'][0]['type'])->toBe('orders')
        ->and($change->renameType($old, 'clients', 'customers'))->toBe(latestDocument());
});

it('treats a plain JSON payload as one resource', function (): void {
    $change = new HelperChange([]);

    expect($change->renameAttribute(['qty' => 2, 'sku' => 'A'], 'qty', 'quantity'))->toBe(['quantity' => 2, 'sku' => 'A'])
        ->and($change->nestAttributes(['line_1' => 'x', 'other' => 1], ['line_1'], 'address'))->toBe(['other' => 1, 'address' => ['line_1' => 'x']]);
});

it('leaves resources without the attribute alone', function (): void {
    $change = new HelperChange;
    $document = ['data' => ['type' => 'customers', 'id' => '1']];

    expect($change->renameAttribute($document, 'a', 'b'))->toBe($document)
        ->and($change->moveAttribute($document, 'a', 'b'))->toBe($document)
        ->and($change->flattenAttributes($document, 'address'))->toBe($document)
        ->and($change->addAttribute($document, 'legacy', 'x'))->toBe(['data' => ['type' => 'customers', 'id' => '1', 'attributes' => ['legacy' => 'x']]]);
});

it('does not overwrite an existing attribute when adding one', function (): void {
    $document = ['data' => ['type' => 'customers', 'attributes' => ['legacy' => 'kept']]];

    expect((new HelperChange)->addAttribute($document, 'legacy', 'default'))->toBe($document);
});

it('moves error pointers with the attribute or relationship they name', function (Closure $down, string $from, string $to): void {
    $document = ['errors' => [
        ['code' => 'validation_failed', 'source' => ['pointer' => $from]],
        ['code' => 'validation_failed', 'source' => ['parameter' => 'filter[status]']],
        ['code' => 'not_found'],
    ]];

    $old = $down(new HelperChange, $document);

    expect($old['errors'][0]['source']['pointer'])->toBe($to)
        ->and(array_slice($old['errors'], 1))->toBe(array_slice($document['errors'], 1));
})->with([
    'rename' => [fn ($c, $d) => $c->renameAttribute($d, 'full_name', 'name'), '/data/attributes/full_name', '/data/attributes/name'],
    'nested member of a renamed object' => [fn ($c, $d) => $c->renameAttribute($d, 'address', 'location'), '/data/attributes/address/line_1', '/data/attributes/location/line_1'],
    'move into an object' => [fn ($c, $d) => $c->moveAttribute($d, 'town', 'address.city'), '/data/attributes/town', '/data/attributes/address/city'],
    'flatten' => [fn ($c, $d) => $c->flattenAttributes($d, 'address', ['line_1' => 'address_line_1']), '/data/attributes/address/line_1', '/data/attributes/address_line_1'],
    'nest' => [fn ($c, $d) => $c->nestAttributes($d, ['line_1'], 'address'), '/data/attributes/line_1', '/data/attributes/address/line_1'],
    'escaped segments' => [fn ($c, $d) => $c->renameAttribute($d, 'a/b~c', 'd~e/f'), '/data/attributes/a~1b~0c', '/data/attributes/d~0e~1f'],
    'removed attribute keeps its pointer' => [fn ($c, $d) => $c->removeAttribute($d, 'full_name'), '/data/attributes/full_name', '/data/attributes/full_name'],
    'other attribute untouched' => [fn ($c, $d) => $c->renameAttribute($d, 'full_name', 'name'), '/data/attributes/email', '/data/attributes/email'],
    'relationship' => [fn ($c, $d) => $c->renameRelationship($d, 'customer', 'client'), '/data/relationships/customer/data/id', '/data/relationships/client/data/id'],
    'relationship rename leaves attributes' => [fn ($c, $d) => $c->renameRelationship($d, 'customer', 'client'), '/data/attributes/customer', '/data/attributes/customer'],
]);
