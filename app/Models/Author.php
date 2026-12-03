<?php

namespace App\Models;

use App\Casts\JsonValue;
use App\Casts\PostgresTextArray;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Author extends LegacyModel
{
    protected $table = 'Author';

    protected $primaryKey = 'id';

    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'expertise' => PostgresTextArray::class,
            'socialLinks' => JsonValue::class,
        ];
    }

    public function articles(): HasMany
    {
        return $this->hasMany(Content::class, 'authorId', 'id');
    }

    public function reviewed(): HasMany
    {
        return $this->hasMany(Content::class, 'reviewerId', 'id');
    }
}
