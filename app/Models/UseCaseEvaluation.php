<?php

namespace App\Models;

use App\Casts\JsonValue;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UseCaseEvaluation extends LegacyModel
{
    protected $table = 'UseCaseEvaluation';

    protected $primaryKey = 'id';

    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'score' => 'float',
            'scoreMax' => 'float',
            'scorePercentage' => 'float',
            'reasons' => JsonValue::class,
            'evidence' => JsonValue::class,
            'missingFields' => JsonValue::class,
            'disqualifiers' => JsonValue::class,
            'fieldProvenance' => JsonValue::class,
            'qualityGates' => JsonValue::class,
            'limitations' => JsonValue::class,
            'inputSnapshot' => JsonValue::class,
            'manualReviewRequired' => 'boolean',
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

    public function method(): BelongsTo
    {
        return $this->belongsTo(UseCaseMethod::class, 'methodId', 'id');
    }
}
