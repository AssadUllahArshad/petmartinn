<?php

namespace App\Models;

class Media extends LegacyModel
{
    protected $table = 'Media';

    protected $primaryKey = 'id';

    public const CREATED_AT = 'createdAt';

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'width' => 'integer',
            'height' => 'integer',
            'bytes' => 'integer',
            'createdAt' => 'immutable_datetime',
        ];
    }
}
