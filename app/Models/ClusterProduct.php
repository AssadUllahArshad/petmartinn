<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClusterProduct extends LegacyCompositeModel
{
    protected $table = 'ClusterProduct';

    public const KEY_COLUMNS = ['clusterId', 'productId'];

    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    public $timestamps = false;

    public function cluster(): BelongsTo
    {
        return $this->belongsTo(ContentCluster::class, 'clusterId', 'id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'productId', 'id');
    }
}
