<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FAQItem extends LegacyModel
{
    protected $table = 'FAQItem';

    protected $primaryKey = 'id';

    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'order' => 'integer',
        ];
    }

    public function content(): BelongsTo
    {
        return $this->belongsTo(Content::class, 'contentId', 'id');
    }
}
