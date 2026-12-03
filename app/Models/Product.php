<?php

namespace App\Models;

use App\Casts\JsonValue;
use App\Casts\PostgresTextArray;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends LegacyModel
{
    protected $table = 'Product';

    protected $primaryKey = 'id';

    public const CREATED_AT = 'createdAt';

    public const UPDATED_AT = 'updatedAt';

    protected function casts(): array
    {
        return [
            'research' => JsonValue::class,
            'keywords' => PostgresTextArray::class,
            'ratingVerified' => 'boolean',
            'features' => PostgresTextArray::class,
            'pros' => PostgresTextArray::class,
            'cons' => PostgresTextArray::class,
            'price' => 'decimal:2',
            'oldPrice' => 'decimal:2',
            'rating' => 'float',
            'reviewCount' => 'integer',
            'featured' => 'boolean',
            'amazonTitleManaged' => 'boolean',
            'amazonCommissionRate' => 'float',
            'estimatedCommissionPerSale' => 'decimal:4',
            'amazonLastSyncAt' => 'immutable_datetime',
            'amazonExpiresAt' => 'immutable_datetime',
            'amazonOpportunityScore' => 'float',
            'amazonManagedFields' => JsonValue::class,
            'affiliateClicks' => 'integer',
            'outboundCtr' => 'float',
            'observedConversionRate' => 'float',
            'observedEarnings' => 'decimal:4',
            'earningsPerClick' => 'decimal:6',
            'performanceMeasuredAt' => 'immutable_datetime',
            'performanceWindowStart' => 'immutable_datetime',
            'performanceWindowEnd' => 'immutable_datetime',
            'openNewTab' => 'boolean',
            'trackClicks' => 'boolean',
            'isDemo' => 'boolean',
            'publishedAt' => 'immutable_datetime',
            'createdAt' => 'immutable_datetime',
            'updatedAt' => 'immutable_datetime',
            'seo' => JsonValue::class,
            'aeo' => JsonValue::class,
        ];
    }

    public function getAmazonAsinAttribute(?string $value): ?string
    {
        return $value ?: data_get($this->research, 'destinationIdentity.asin');
    }

    public function verifiedSpecs(): HasMany
    {
        return $this->hasMany(ProductSpec::class, 'productId', 'id');
    }

    public function decisionEvaluations(): HasMany
    {
        return $this->hasMany(UseCaseEvaluation::class, 'productId', 'id');
    }

    public function useCaseScores(): HasMany
    {
        return $this->hasMany(ProductUseCaseScore::class, 'productId', 'id');
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class, 'brandId', 'id');
    }

    public function clusters(): HasMany
    {
        return $this->hasMany(ClusterProduct::class, 'productId', 'id');
    }

    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class, 'productId', 'id');
    }

    public function categories(): HasMany
    {
        return $this->hasMany(ProductCategory::class, 'productId', 'id');
    }

    public function clicks(): HasMany
    {
        return $this->hasMany(AffiliateClick::class, 'productId', 'id');
    }

    public function recommendations(): HasMany
    {
        return $this->hasMany(ContentProduct::class, 'productId', 'id');
    }

    public function relatedFrom(): HasMany
    {
        return $this->hasMany(ProductRelation::class, 'fromId', 'id');
    }

    public function relatedTo(): HasMany
    {
        return $this->hasMany(ProductRelation::class, 'toId', 'id');
    }

    public function evidenceRelationsFrom(): HasMany
    {
        return $this->hasMany(ProductEvidenceRelation::class, 'fromId', 'id');
    }

    public function evidenceRelationsTo(): HasMany
    {
        return $this->hasMany(ProductEvidenceRelation::class, 'toId', 'id');
    }
}
