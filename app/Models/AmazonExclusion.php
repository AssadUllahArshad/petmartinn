<?php

namespace App\Models;

class AmazonExclusion extends LegacyModel
{
    protected $table = 'AmazonExclusion';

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
