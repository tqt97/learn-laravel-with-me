<?php

namespace Database\Factories;

use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    protected $model = Product::class;

    public function definition(): array
    {
        return [
            // Tạo tên sản phẩm tự nhiên hơn, ví dụ: "Laptop Pro 452"
            'name' => fake()->words(2, true).' '.fake()->numberBetween(100, 999),
            // Giá ngẫu nhiên từ 50,000 đến 5,000,000 (làm tròn nghìn)
            'price' => fake()->numberBetween(50, 5000) * 1000,
            // Tồn kho mặc định từ 10 đến 100
            'stock' => fake()->numberBetween(10, 100),
        ];
    }

    /**
     * State riêng để tạo sản phẩm đã hết hàng (rất tiện khi viết Test)
     */
    public function outOfStock(): static
    {
        return $this->state(fn (array $attributes) => [
            'stock' => 0,
        ]);
    }
}
