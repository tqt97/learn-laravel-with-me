<?php

namespace Database\Factories;

use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_code' => 'ORD-'.fake()->unique()->numerify('##########'),
            'shipping_address' => fake()->address(),
            'subtotal' => 0,
            'discount_amount' => 0,
            'shipping_fee' => 0,
            'tax_amount' => 0,
            'total_amount' => 0,
            'status' => OrderStatus::PENDING,
        ];
    }
}
