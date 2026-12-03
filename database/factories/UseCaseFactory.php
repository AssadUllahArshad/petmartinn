<?php

namespace Database\Factories;

use App\Models\UseCase;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<UseCase> */
class UseCaseFactory extends Factory
{
    protected $model = UseCase::class;

    public function definition(): array
    {
        return ['name' => 'Migration test case', 'slug' => fake()->unique()->slug(), 'methodVersion' => 'test'];
    }
}
