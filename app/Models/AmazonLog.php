<?php

namespace App\Models;

class AmazonLog extends LegacyModel
{
    protected $table = 'AmazonLog';

    protected $primaryKey = 'id';

    public const CREATED_AT = 'createdAt';

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'createdAt' => 'immutable_datetime',
        ];
    }
}
