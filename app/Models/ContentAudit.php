<?php

namespace App\Models;

use App\Casts\JsonValue;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContentAudit extends LegacyModel
{
    protected $table = 'ContentAudit';

    protected $primaryKey = 'id';

    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'gates' => JsonValue::class,
            'evidence' => JsonValue::class,
            'reviewedAt' => 'immutable_datetime',
        ];
    }

    public function page(): BelongsTo
    {
        return $this->belongsTo(PageManifest::class, 'pageId', 'id');
    }
}
