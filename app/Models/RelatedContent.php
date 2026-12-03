<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RelatedContent extends LegacyCompositeModel
{
    protected $table = 'RelatedContent';

    public const KEY_COLUMNS = ['fromId', 'toId'];

    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    public $timestamps = false;

    public function from(): BelongsTo
    {
        return $this->belongsTo(Content::class, 'fromId', 'id');
    }

    public function to(): BelongsTo
    {
        return $this->belongsTo(Content::class, 'toId', 'id');
    }
}
