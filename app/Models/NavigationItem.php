<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class NavigationItem extends LegacyModel
{
    protected $table = 'NavigationItem';

    protected $primaryKey = 'id';

    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'order' => 'integer',
            'visible' => 'boolean',
            'featured' => 'boolean',
        ];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(NavigationItem::class, 'parentId', 'id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(NavigationItem::class, 'parentId', 'id');
    }
}
