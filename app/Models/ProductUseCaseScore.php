<?php

namespace App\Models;

use App\Casts\JsonValue;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductUseCaseScore extends LegacyModel
{
    protected $table = 'ProductUseCaseScore';

    protected $primaryKey = 'id';

    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'score' => 'float',
            'reasons' => JsonValue::class,
            'evidence' => JsonValue::class,
            'calculatedAt' => 'immutable_datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'productId', 'id');
    }

    public function useCase(): BelongsTo
    {
        return $this->belongsTo(UseCase::class, 'useCaseId', 'id');
    }
}
