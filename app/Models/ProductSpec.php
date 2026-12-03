<?php

namespace App\Models;

use App\Casts\JsonValue;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductSpec extends LegacyModel
{
    protected $table = 'ProductSpec';

    protected $primaryKey = 'id';

    public const CREATED_AT = 'createdAt';

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'resolvedAt' => 'immutable_datetime',
            'specValue' => JsonValue::class,
            'verifiedAt' => 'immutable_datetime',
            'confidence' => 'float',
            'isVolatile' => 'boolean',
            'validUntil' => 'immutable_datetime',
            'decisionCritical' => 'boolean',
            'createdAt' => 'immutable_datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'productId', 'id');
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(EvidenceSource::class, 'sourceId', 'id');
    }
}
