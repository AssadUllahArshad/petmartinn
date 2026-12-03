<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClusterCategory extends LegacyCompositeModel
{
    protected $table = 'ClusterCategory';

    public const KEY_COLUMNS = ['clusterId', 'categoryId'];

    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    public $timestamps = false;

    public function cluster(): BelongsTo
    {
        return $this->belongsTo(ContentCluster::class, 'clusterId', 'id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'categoryId', 'id');
    }
}
