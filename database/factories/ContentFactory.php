<?php

namespace Database\Factories;

use App\Models\Content;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Content> */
class ContentFactory extends Factory
{
    protected $model = Content::class;

    public function definition(): array
    {
        return ['title' => 'Migration test article', 'slug' => fake()->unique()->slug(), 'type' => 'BLOG', 'status' => 'DRAFT'];
    }
}
