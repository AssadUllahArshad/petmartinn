<?php

namespace App\Models;

use App\Casts\JsonValue;
use App\Casts\PostgresTextArray;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Content extends LegacyModel
{
    protected $table = 'Content';

    protected $primaryKey = 'id';

    public const CREATED_AT = 'createdAt';

    public const UPDATED_AT = 'updatedAt';

    protected function casts(): array
    {
        return [
            'production' => JsonValue::class,
            'blocks' => JsonValue::class,
            'specialized' => JsonValue::class,
            'seo' => JsonValue::class,
            'aeo' => JsonValue::class,
            'tags' => PostgresTextArray::class,
            'reviewedAt' => 'immutable_datetime',
            'publishedAt' => 'immutable_datetime',
            'createdAt' => 'immutable_datetime',
            'updatedAt' => 'immutable_datetime',
        ];
    }

    public function manifest(): HasOne
    {
        return $this->hasOne(PageManifest::class, 'contentId', 'id');
    }

    public function cluster(): BelongsTo
    {
        return $this->belongsTo(ContentCluster::class, 'clusterId', 'id');
    }

    public function pillarFor(): HasMany
    {
        return $this->hasMany(ContentCluster::class, 'pillarId', 'id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(Author::class, 'authorId', 'id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(Author::class, 'reviewerId', 'id');
    }

    public function sources(): HasMany
    {
        return $this->hasMany(SourceReference::class, 'contentId', 'id');
    }

    public function faqs(): HasMany
    {
        return $this->hasMany(FAQItem::class, 'contentId', 'id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(ContentProduct::class, 'contentId', 'id');
    }

    public function categories(): HasMany
    {
        return $this->hasMany(ContentCategory::class, 'contentId', 'id');
    }

    public function affiliateClicks(): HasMany
    {
        return $this->hasMany(AffiliateClick::class, 'contentId', 'id');
    }

    public function relatedFrom(): HasMany
    {
        return $this->hasMany(RelatedContent::class, 'fromId', 'id');
    }

    public function relatedTo(): HasMany
    {
        return $this->hasMany(RelatedContent::class, 'toId', 'id');
    }
}
