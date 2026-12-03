<?php

namespace App\Models;

use App\Casts\JsonValue;
use App\Casts\PostgresTextArray;

class AmazonImportRule extends LegacyModel
{
    protected $table = 'AmazonImportRule';

    protected $primaryKey = 'id';

    public const CREATED_AT = null;

    public const UPDATED_AT = 'updatedAt';

    protected function casts(): array
    {
        return [
            'exactTerms' => PostgresTextArray::class,
            'excludedTerms' => PostgresTextArray::class,
            'fallbacks' => JsonValue::class,
            'commissionRate' => 'float',
            'commissionVerifiedAt' => 'immutable_datetime',
            'commissionValidUntil' => 'immutable_datetime',
            'syncFields' => PostgresTextArray::class,
            'updatedAt' => 'immutable_datetime',
        ];
    }
}
