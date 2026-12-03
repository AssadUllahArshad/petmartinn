<?php

namespace App\Models;

use App\Casts\JsonValue;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ContentCluster extends LegacyModel
{
    protected $table = 'ContentCluster';

    protected $primaryKey = 'id';

    public const CREATED_AT = null;

    public const UPDATED_AT = 'updatedAt';

    protected function casts(): array
    {
        return [
            'planning' => JsonValue::class,
            'qualification' => JsonValue::class,
            'targets' => JsonValue::class,
            'updatedAt' => 'immutable_datetime',
        ];
    }

    public function pillar(): BelongsTo
    {
        return $this->belongsTo(Content::class, 'pillarId', 'id');
    }

    public function articles(): HasMany
    {
        return $this->hasMany(Content::class, 'clusterId', 'id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(ClusterProduct::class, 'clusterId', 'id');
    }

    public function categories(): HasMany
    {
        return $this->hasMany(ClusterCategory::class, 'clusterId', 'id');
    }
}
