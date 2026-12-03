<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SourceReference extends LegacyModel
{
    protected $table = 'SourceReference';

    protected $primaryKey = 'id';

    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'accessedAt' => 'immutable_datetime',
        ];
    }

    public function content(): BelongsTo
    {
        return $this->belongsTo(Content::class, 'contentId', 'id');
    }
}
