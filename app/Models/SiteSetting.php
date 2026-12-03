<?php

namespace App\Models;

use App\Casts\JsonValue;

class SiteSetting extends LegacyModel
{
    protected $table = 'SiteSetting';

    protected $primaryKey = 'key';

    public const CREATED_AT = null;

    public const UPDATED_AT = 'updatedAt';

    protected function casts(): array
    {
        return [
            'value' => JsonValue::class,
            'updatedAt' => 'immutable_datetime',
        ];
    }
}
