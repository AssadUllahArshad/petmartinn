<?php

namespace Database\Factories;

use App\Models\EvidenceSource;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EvidenceSource> */
class EvidenceSourceFactory extends Factory
{
    protected $model = EvidenceSource::class;

    public function definition(): array
    {
        return ['title' => 'Migration test source', 'url' => 'https://example.invalid/source', 'sourceType' => 'OTHER'];
    }
}
