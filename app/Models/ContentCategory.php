<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContentCategory extends LegacyCompositeModel
{
    protected $table = 'ContentCategory';

    public const KEY_COLUMNS = ['contentId', 'categoryId'];

    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    public $timestamps = false;

    public function content(): BelongsTo
    {
        return $this->belongsTo(Content::class, 'contentId', 'id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'categoryId', 'id');
    }
}
