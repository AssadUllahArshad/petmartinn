<?php

namespace Database\Factories;

use App\Models\AdminUser;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AdminUser> */
class AdminUserFactory extends Factory
{
    protected $model = AdminUser::class;

    public function definition(): array
    {
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/bcryptjs.json')), true, 512, JSON_THROW_ON_ERROR);

        return ['name' => fake()->name(), 'email' => fake()->unique()->safeEmail(), 'passwordHash' => $fixture['hash'], 'role' => 'EDITOR', 'active' => true];
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['active' => false]);
    }

    public function owner(): static
    {
        return $this->state(fn () => ['role' => 'OWNER']);
    }
}
