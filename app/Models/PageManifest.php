<?php

namespace App\Models;

use App\Casts\JsonValue;
use App\Casts\PostgresTextArray;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PageManifest extends LegacyModel
{
    protected $table = 'PageManifest';

    protected $primaryKey = 'id';

    public const CREATED_AT = null;

    public const UPDATED_AT = 'updatedAt';

    protected function casts(): array
    {
        return [
            'secondaryKeywords' => PostgresTextArray::class,
            'indexable' => 'boolean',
            'uniqueFacts' => JsonValue::class,
            'sourceIds' => PostgresTextArray::class,
            'lastVerified' => 'immutable_datetime',
            'dataCompleteness' => 'float',
            'sourceConfidence' => 'float',
            'qualityGate' => JsonValue::class,
            'updatedAt' => 'immutable_datetime',
        ];
    }

    public function content(): BelongsTo
    {
        return $this->belongsTo(Content::class, 'contentId', 'id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(PageManifest::class, 'parentId', 'id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(PageManifest::class, 'parentId', 'id');
    }

    public function audits(): HasMany
    {
        return $this->hasMany(ContentAudit::class, 'pageId', 'id');
    }

    public function metrics(): HasMany
    {
        return $this->hasMany(PageMetric::class, 'pageId', 'id');
    }
}
