<?php

namespace App\Models;

use App\Casts\JsonValue;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Brand extends LegacyModel
{
    protected $table = 'Brand';

    protected $primaryKey = 'id';

    public const CREATED_AT = null;

    public const UPDATED_AT = 'updatedAt';

    protected function casts(): array
    {
        return [
            'featured' => 'boolean',
            'seo' => JsonValue::class,
            'aeo' => JsonValue::class,
            'updatedAt' => 'immutable_datetime',
        ];
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'brandId', 'id');
    }
}
