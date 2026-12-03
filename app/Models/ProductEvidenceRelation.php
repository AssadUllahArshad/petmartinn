<?php

namespace App\Models;

use App\Casts\JsonValue;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductEvidenceRelation extends LegacyModel
{
    protected $table = 'ProductEvidenceRelation';

    protected $primaryKey = 'id';

    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'reasons' => JsonValue::class,
            'evidence' => JsonValue::class,
            'verifiedAt' => 'immutable_datetime',
        ];
    }

    public function from(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'fromId', 'id');
    }

    public function to(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'toId', 'id');
    }
}
