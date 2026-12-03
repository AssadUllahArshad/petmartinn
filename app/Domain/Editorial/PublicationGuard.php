<?php

namespace App\Domain\Editorial;

use App\Models\AdminUser;
use App\Models\Author;
use App\Models\Content;
use App\Models\ContentCluster;
use App\Models\EvidenceSource;
use App\Models\LegacyModel;
use App\Models\Product;
use Illuminate\Validation\ValidationException;

class PublicationGuard
{
    public function __construct(private ContentBlocks $blocks) {}

    public function check(string $resource, LegacyModel $record, array $data, array $before, AdminUser $actor): void
    {
        if ($record instanceof Product) {
            $this->protectedMetadata($before['research'] ?? new \stdClass, $data['research'] ?? new \stdClass, ['truth', 'localCompletion', 'localWalking', 'localMaster', 'fullContent', 'affiliateControl', 'affiliateStatus']);
            if (($before['affiliateUrl'] ?? '') !== '' && ($data['affiliateUrl'] ?? '') !== $before['affiliateUrl']) {
                $this->fail('affiliateUrl', 'Use the owner Affiliate Links dashboard to replace destinations with mapping verification and exact URL history.');
            }
            if (empty($before['affiliateUrl']) && ! empty($data['affiliateUrl']) && $actor->role !== 'OWNER') {
                $this->fail('affiliateUrl', 'Only the owner can assign affiliate destinations.');
            }
            if (($before['source'] ?? 'MANUAL') !== 'MANUAL' && ($data['amazonAsin'] ?? null) !== ($before['amazonAsin'] ?? null)) {
                $this->fail('amazonAsin', 'Imported ASINs are managed by Amazon Finder.');
            }
            $research = $data['research'] ?? new \stdClass;
            if ($this->canonical(data_get($before, 'research.imageWorkflow')) !== $this->canonical(data_get($data, 'research.imageWorkflow'))) {
                $image = data_get($research, 'imageWorkflow');
                if (in_array(data_get($image, 'rights_status'), ['RIGHTS_VERIFIED', 'OWNER_PROVIDED', 'LICENSED', 'GENERIC_ALLOWED'], true)) {
                    $evidence = data_get($image, 'permissionEvidence', []);
                    if ($actor->role !== 'OWNER' || ! is_array($evidence) || ! count($evidence) || EvidenceSource::whereIn('id', $evidence)->count() !== count(array_unique($evidence))) {
                        $this->fail('research', 'Owner clearance and existing image permission evidence are required.');
                    }
                }
            }
            if (! empty(data_get($research, 'primaryPublicReview'))) {
                $review = Content::with('products')->find(data_get($research, 'primaryPublicReview'));
                $family = data_get($research, 'fullContent.scope') === 'PRODUCT_FAMILY_GUIDE' && data_get($research, 'fullContent.sourceState') === 'SOURCE_COMPLETE_READY_FOR_EDITOR';
                if (! $record->exists || ! $review || ! ($review->type === 'REVIEW' && $review->products->sortBy('order')->first()?->productId === $record->id || $family && $review->type === 'BUYING_GUIDE' && $review->products->contains('productId', $record->id))) {
                    $this->fail('research', 'Primary Public Review must reference this product as the main review subject or its source-complete family guide.');
                }
            }
            if (($data['status'] ?? 'DRAFT') === 'PUBLISHED') {
                if (($before['source'] ?? '') === 'AMAZON_MOCK') {
                    $this->fail('status', 'Mock Amazon imports must remain drafts.');
                }
                if (empty($before['publishedAt']) && (data_get($research, 'verificationStatus') !== 'VERIFIED' || ! data_get($research, 'sourceUrls') || ! $this->validPastDate(data_get($research, 'lastVerified')))) {
                    $this->fail('status', 'Verify product research, source URLs and last-verified date before publishing.');
                }
                if (empty($data['affiliateUrl']) && empty($data['allowMissingAffiliateLinks'])) {
                    $this->fail('allowMissingAffiliateLinks', 'Recommended products are missing affiliate links. Review and explicitly override to publish anyway.');
                }
            }
        }
        if ($record instanceof Content) {
            $this->protectedMetadata($before['production'] ?? new \stdClass, $data['production'] ?? new \stdClass, ['localCompletion', 'localWalking', 'localMaster', 'fullContent']);
            $this->blocks->validate($data['blocks'] ?? [], $before['blocks'] ?? []);
            $legacyDestinations = [];
            foreach ($before['blocks'] ?? [] as $block) {
                if (data_get($block, 'type') === 'product' && data_get($block, 'productId') && data_get($block, 'affiliateUrl') !== null) {
                    $legacyDestinations[data_get($block, 'productId')][] = data_get($block, 'affiliateUrl');
                }
            }
            $productsById = Product::whereIn('id', $this->blocks->productIds($data['blocks'] ?? []))->get()->keyBy('id');
            foreach ($data['blocks'] ?? [] as $block) {
                if (data_get($block, 'type') !== 'product' || data_get($block, 'affiliateUrl') === null) {
                    continue;
                }
                $id = data_get($block, 'productId');
                $url = data_get($block, 'affiliateUrl');
                if ($url !== '' && $url !== $productsById->get($id)?->affiliateUrl && ! in_array($url, $legacyDestinations[$id] ?? [], true)) {
                    $this->fail('blocks', 'Manage destinations through owner affiliate verification; article blocks cannot assign a different product destination.');
                }
            }

            if (($data['status'] ?? 'DRAFT') === 'PUBLISHED') {
                if (($data['reviewMethod'] ?? '') === 'Hands-on Tested' && ! trim((string) data_get($data, 'specialized.testingEvidence', ''))) {
                    $this->fail('reviewMethod', 'Hands-on Tested requires genuine testing evidence before publication.');
                }
                $ids = array_values(array_unique([...($data['productIds'] ?? []), ...$this->blocks->productIds($data['blocks'] ?? [])]));
                $products = Product::whereIn('id', $ids)->get();
                if ($products->contains('source', 'AMAZON_MOCK')) {
                    $this->fail('productIds', 'Mock research products must not be publicly recommended.');
                }
                foreach ($products as $product) {
                    $override = collect($data['blocks'] ?? [])->first(fn ($block) => data_get($block, 'type') === 'product' && data_get($block, 'productId') === $product->id);
                    if (! (data_get($override, 'affiliateUrl') ?? $product->affiliateUrl) && empty($data['allowMissingAffiliateLinks'])) {
                        $this->fail('allowMissingAffiliateLinks', 'Recommended products are missing affiliate links. Review and explicitly override to publish anyway.');
                    }
                }
            }
            if (($data['type'] ?? '') === 'HEALTH' && in_array($data['status'] ?? '', ['REVIEWED', 'PUBLISHED'], true)) {
                $reviewer = Author::find($data['reviewerId'] ?? null);
                if (empty($data['authorId']) || ! $reviewer || $reviewer->type !== 'Veterinary Reviewer' || ! trim($reviewer->credentials ?? '') || ! $this->validPastDate($data['reviewedAt'] ?? null) || empty($data['sources']) || ! trim($data['disclaimer'] ?? '')) {
                    $this->fail('status', 'Reviewed health content requires an author, credentialed veterinary reviewer, valid review date, sources, and veterinary disclaimer.');
                }
            }
            if ($record->exists && array_key_exists('clusterId', $data) && ContentCluster::where('pillarId', $record->id)->when($data['clusterId'], fn ($q, $id) => $q->where('id', '<>', $id))->exists()) {
                $this->fail('clusterId', 'Change the current cluster’s pillar before moving this pillar article.');
            }
        }
        foreach (['searchVolume', 'keywordDifficulty', 'cpc'] as $key) {
            $value = data_get($data, 'seo.'.$key);
            if ($value !== null && (! is_numeric($value) || (float) $value < 0 || $key === 'keywordDifficulty' && (float) $value > 100 || ! trim((string) data_get($data, 'seo.metricSource', '')))) {
                $this->fail('seo', 'Valid keyword metrics require a source, market and date; leave unknown values blank.');
            }
        }
        foreach (['seo.canonical', 'seo.ogImage'] as $key) {
            if (data_get($data, $key) && ! $this->blocks->safeUrl(data_get($data, $key), $key === 'seo.ogImage')) {
                $this->fail('seo', 'Enter a valid canonical or social image URL.');
            }
        }
    }

    public function canonical(mixed $value): string
    {
        $sort = function ($value) use (&$sort) {
            if (is_object($value)) {
                $value = (array) $value;
                ksort($value);

                return (object) array_map($sort, $value);
            }
            if (is_array($value)) {
                if (! array_is_list($value)) {
                    ksort($value);
                }

                return array_map($sort, $value);
            }

            return $value;
        };

        return json_encode($sort($value), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    private function protectedMetadata(mixed $before, mixed $after, array $keys): void
    {
        foreach ($keys as $key) {
            if (! app(CompletionPolicy::class)->metadataKeyEqual($before, $after, $key)) {
                $this->fail($key, 'Use the dedicated evidence workflow to change '.$key.'; generic editing cannot grant approval.');
            }
        }
    }

    private function validPastDate(mixed $date): bool
    {
        try {
            return is_string($date) && $date !== '' && new \DateTimeImmutable($date) <= now();
        } catch (\Throwable) {
            return false;
        }
    }

    private function fail(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
