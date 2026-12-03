<?php

namespace App\Models;

use App\Casts\JsonValue;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Category extends LegacyModel
{
    protected $table = 'Category';

    protected $primaryKey = 'id';

    public const CREATED_AT = null;

    public const UPDATED_AT = 'updatedAt';

    protected function casts(): array
    {
        return [
            'featured' => 'boolean',
            'order' => 'integer',
            'seo' => JsonValue::class,
            'aeo' => JsonValue::class,
            'updatedAt' => 'immutable_datetime',
        ];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'parentId', 'id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Category::class, 'parentId', 'id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(ProductCategory::class, 'categoryId', 'id');
    }

    public function content(): HasMany
    {
        return $this->hasMany(ContentCategory::class, 'categoryId', 'id');
    }

    public function clusters(): HasMany
    {
        return $this->hasMany(ClusterCategory::class, 'categoryId', 'id');
    }
}
