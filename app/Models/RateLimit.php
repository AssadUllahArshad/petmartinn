<?php

namespace App\Models;

class RateLimit extends LegacyModel
{
    protected $table = 'RateLimit';

    protected $primaryKey = 'key';

    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'count' => 'integer',
            'expiresAt' => 'immutable_datetime',
        ];
    }
}
