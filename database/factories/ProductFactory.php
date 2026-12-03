<?php

namespace Database\Factories;

use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Product> */
class ProductFactory extends Factory
{
    protected $model = Product::class;

    public function definition(): array
    {
        return ['title' => 'Migration test product', 'slug' => fake()->unique()->slug(), 'affiliateUrl' => '', 'status' => 'DRAFT'];
    }
}
