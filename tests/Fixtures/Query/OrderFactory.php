<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Tests\Fixtures\Query;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Order> */
final class OrderFactory extends Factory
{
    protected $model = Order::class;

    public function definition(): array
    {
        return [
            'customer_id' => Customer::factory(),
            'reference' => 'ORD-'.Str::random(6),
            'status' => fake()->randomElement(['pending', 'paid', 'shipped']),
            'total' => fake()->numberBetween(100, 90_000),
        ];
    }
}
