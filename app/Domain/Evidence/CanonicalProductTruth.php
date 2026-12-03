<?php

namespace App\Domain\Evidence;

use App\Domain\Affiliate\AffiliatePolicy;
use App\Models\Product;
use Illuminate\Validation\ValidationException;

class CanonicalProductTruth
{
    public function get(string $id): array
    {
        $product = Product::with(['verifiedSpecs.source', 'evidenceRelationsFrom'])->findOrFail($id);
        $metadata = null;
        try {
            $metadata = app(FoundationMetadata::class)->parse(data_get($product->research, 'truth'));
        } catch (ValidationException) {
        }$readiness = app(FoundationPolicy::class)->readiness($product, $product->verifiedSpecs->all(), $metadata, (int) now()->valueOf());
        $fact = fn ($key) => collect($readiness['facts'])->firstWhere('key', $key)['value'] ?? null;
        $identity = [];
        foreach (['product_name' => 'exact_product_name', 'brand_name' => 'brand', 'model_name' => 'model', 'variant_name' => 'variant_title', 'manufacturer' => 'manufacturer', 'species' => 'species', 'category' => 'category', 'subcategory' => 'subcategory', 'product_type' => 'product_type', 'life_stage' => 'life_stage', 'asin' => 'asin', 'gtin' => 'gtin', 'upc' => 'upc', 'ean' => 'ean'] as $key => $source) {
            $identity[$key] = $fact($source);
        }
        $affiliate = ['epistemic_class' => 'AUDIT_OPERATIONAL', 'merchant' => $product->merchant, 'normal_product_url' => $fact('merchant_url'), 'affiliate_url' => $product->affiliateUrl ?: null, 'affiliate_status' => $product->affiliateUrl ? (data_get($metadata, 'affiliate_status') ?: 'NEEDS_REVIEW') : 'MISSING', 'cta_text' => $product->buttonText, 'last_checked' => data_get($metadata, 'affiliate_last_checked')];
        $recorded = $affiliate['affiliate_status'];
        $affiliate['affiliate_status'] = app(AffiliatePolicy::class)->status($product);
        $affiliate['recorded_audit_status'] = $recorded;

        return ['product_id' => $product->id, 'sections' => ['IDENTITY' => [...$identity, 'cms_status' => $product->status, 'verification' => $readiness['verification_status']], 'VERIFIED SPECS' => $readiness['facts'], 'SOURCES' => $product->verifiedSpecs->map(fn ($o) => ['id' => $o->source->id, 'url' => $o->source->url, 'publisher' => $o->source->publisher, 'retrieved_at' => $o->source->retrievedAt, 'verified_at' => $o->verifiedAt, 'confidence' => $o->confidence, 'priority' => TruthPolicy::PRIORITY[$o->source->sourceType] ?? null, 'conflict' => $o->conflictStatus, 'value_state' => $o->valueState, 'reason' => $o->stateReason])->all(), 'EDITORIAL' => ['epistemic_class' => 'EDITORIAL_JUDGMENT', 'quick_verdict' => $product->ourTake ?: null, 'pros' => $product->pros ?: null, 'cons' => $product->cons ?: null, 'best_for' => $product->bestFor ?: null, 'not_ideal_for' => $product->notIdealFor ?: null, 'approved_by' => data_get($metadata, 'editorial_approved_by')], 'IMAGES' => data_get($metadata, 'images'), 'AFFILIATE' => $affiliate, 'AUDIT' => [...$readiness, 'metadata' => $metadata]], 'readiness' => $readiness, 'affiliate_status' => $affiliate['affiliate_status']];
    }
}
