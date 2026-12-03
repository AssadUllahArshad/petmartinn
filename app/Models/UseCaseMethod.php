<?php

namespace App\Models;

use App\Casts\JsonValue;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class UseCaseMethod extends LegacyModel
{
    protected $table = 'UseCaseMethod';

    protected $primaryKey = 'id';

    public const CREATED_AT = 'createdAt';

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'definition' => JsonValue::class,
            'createdAt' => 'immutable_datetime',
        ];
    }

    public function useCase(): BelongsTo
    {
        return $this->belongsTo(UseCase::class, 'useCaseId', 'id');
    }

    public function evaluations(): HasMany
    {
        return $this->hasMany(UseCaseEvaluation::class, 'methodId', 'id');
    }
}
