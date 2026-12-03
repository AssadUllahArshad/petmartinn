<?php

namespace App\Models;

use App\Casts\JsonValue;

class EditorialRecord extends LegacyModel
{
    protected $table = 'EditorialRecord';

    protected $primaryKey = 'id';

    public const CREATED_AT = null;

    public const UPDATED_AT = 'updatedAt';

    protected function casts(): array
    {
        return [
            'data' => JsonValue::class,
            'updatedAt' => 'immutable_datetime',
        ];
    }
}
