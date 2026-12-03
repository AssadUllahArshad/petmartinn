<?php

namespace App\Models;

use App\Casts\JsonValue;

class AmazonSearchBatch extends LegacyModel
{
    protected $table = 'AmazonSearchBatch';

    protected $primaryKey = 'id';

    public const CREATED_AT = 'createdAt';

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'mock' => 'boolean',
            'query' => JsonValue::class,
            'results' => JsonValue::class,
            'createdAt' => 'immutable_datetime',
            'expiresAt' => 'immutable_datetime',
        ];
    }
}
