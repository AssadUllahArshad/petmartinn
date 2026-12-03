<?php

namespace App\Models;

use App\Casts\JsonValue;
use Illuminate\Database\Eloquent\Relations\HasMany;

class UseCase extends LegacyModel
{
    protected $table = 'UseCase';

    protected $primaryKey = 'id';

    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'decisionModel' => JsonValue::class,
            'requirements' => JsonValue::class,
            'exclusions' => JsonValue::class,
        ];
    }

    public function methods(): HasMany
    {
        return $this->hasMany(UseCaseMethod::class, 'useCaseId', 'id');
    }

    public function evaluations(): HasMany
    {
        return $this->hasMany(UseCaseEvaluation::class, 'useCaseId', 'id');
    }

    public function scores(): HasMany
    {
        return $this->hasMany(ProductUseCaseScore::class, 'useCaseId', 'id');
    }
}
