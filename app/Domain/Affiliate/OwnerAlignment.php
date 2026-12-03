<?php

namespace App\Domain\Affiliate;

use App\Domain\Database\MySqlNamedLock;
use App\Domain\Admin\RecordSnapshot;
use App\Domain\Seo\ContentPath;
use App\Domain\Seo\RedirectPolicy;
use App\Models\AdminUser;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Content;
use App\Models\EditorialRecord;
use App\Models\EvidenceSource;
use App\Models\Product;
use App\Models\ProductSpec;
use App\Models\SourceReference;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class OwnerAlignment
{
    public function __construct(private MySqlNamedLock $locks) {}

    public function plan(): array
    {
        return json_decode(file_get_contents(database_path('schema/affiliate-owner-alignment.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function apply(AdminUser $owner): array
    {
        Gate::authorize('owner');
        abort_unless($owner->active && $owner->role === 'OWNER' && auth()->id() === $owner->id, 403);
        $plan = $this->plan();

        return $this->locks->synchronized('affiliate:owner-alignment', fn (): array => DB::transaction(function () use ($owner, $plan): array {
            $products = Product::where('isDemo', false)->where('source', '<>', 'AMAZON_MOCK')->orderBy('id')->lockForUpdate()->get();
            if ($products->count() !== 110 || $products->pluck('id')->sort()->values()->all() !== collect(array_keys($plan['expectedUrls']))->sort()->values()->all()) {
                throw new \RuntimeException('The authorized 110-product inventory changed. No records were written.');
            }
            foreach ($products as $product) {
                if (! hash_equals($plan['expectedUrls'][$product->id], hash('sha256', $product->affiliateUrl))) {
                    throw new \RuntimeException('An authorized URL changed. No URL is replaced by this operation.');
                }
            }
            $changed = [];
            foreach ($products as $product) {
                $correction = $plan['corrections'][$product->id] ?? null;
                $identityCurrent = ! $correction || ($product->title === $correction['title'] && data_get($product->research, 'model') === $correction['model'] && data_get($product->research, 'exactVariant') === $correction['variant']);
                if (data_get($product->research, 'affiliateControl.ownerAuthorization.batch') === $plan['batch'] && $identityCurrent) {
                    continue;
                }
                $this->revision('products', $product, $owner, 'Owner-authorized product alignment');
                if (isset($plan['corrections'][$product->id])) {
                    $changed[$product->id] = ['old' => $product->title, 'model' => data_get($product->research, 'model'), 'data' => $plan['corrections'][$product->id]];
                    $this->correctProduct($product, $plan['corrections'][$product->id], $owner);
                }
                $research = json_decode(json_encode($product->research ?: new \stdClass, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
                $asin = app(AffiliatePolicy::class)->asin($product->affiliateUrl);
                if ($asin && ! isset($research['destinationIdentity'])) {
                    $research['destinationIdentity'] = ['asin' => $asin, 'basis' => 'Extracted verbatim from owner-supplied product URL; no independent verification claimed'];
                }
                if ($asin && ! Product::where('id', '<>', $product->id)->where('amazonAsin', $asin)->exists()) {
                    $product->setAttribute('amazonAsin', $asin);
                }
                $control = $research['affiliateControl'] ?? [];
                $unresolved = $plan['unresolved'][$product->id] ?? null;
                $control['ownerAuthorization'] = ['batch' => $plan['batch'], 'productId' => $product->id, 'url' => $product->affiliateUrl, 'by' => $owner->id, 'at' => now()->utc()->toIso8601String(), 'scope' => 'OWNER_SUPPLIED_URL_AND_EVIDENCE_BACKED_ALIGNMENT', 'authorization' => $plan['authorization'], 'independentVerificationClaimed' => false];
                $evidence = app(MappingSafety::class)->evidence($product->id);
                $control['identityAlignment'] = ['batch' => $plan['batch'], 'productId' => $product->id, 'url' => $product->affiliateUrl, 'status' => $unresolved ? 'UNRESOLVED' : 'OWNER_AUTHORIZED_ALIGNED', 'basis' => isset($plan['corrections'][$product->id]) || ($evidence['auditClassification'] ?? '') === 'CORROBORATED' ? 'CATALOG_CORROBORATION_WITH_SOURCE_LIMITS' : 'OWNER_SUPPLIED_IDENTITY_WITH_EXISTING_MANUFACTURER_RESEARCH_NO_KNOWN_CONFLICT', 'reason' => $unresolved, 'asin' => app(AffiliatePolicy::class)->asin($product->affiliateUrl), 'independentAmazonVerification' => false];
                $control['disabled'] = (bool) $unresolved;
                $control['verificationHistory'][] = ['at' => now()->utc()->toIso8601String(), 'by' => $owner->id, 'state' => 'OWNER_AUTHORIZED', 'previousUrl' => $product->affiliateUrl, 'nextUrl' => $product->affiliateUrl, 'note' => $plan['authorization'], 'previousVerification' => $control['verification'] ?? null, 'alignmentStatus' => $control['identityAlignment']['status']];
                $research['affiliateControl'] = $control;
                $product->forceFill(['research' => $research]);
                $research['affiliateControl']['identityAlignment']['fingerprint'] = app(MappingSafety::class)->fingerprint($product);
                $product->forceFill(['research' => $research])->save();
                $audit = new AuditLog;
                $audit->forceFill(['adminId' => $owner->id, 'action' => 'affiliate_owner_authorized', 'entity' => 'Product', 'entityId' => $product->id, 'detail' => json_encode(['batch' => $plan['batch'], 'previousUrl' => $product->affiliateUrl, 'nextUrl' => $product->affiliateUrl, 'authorization' => $control['ownerAuthorization'], 'alignment' => $research['affiliateControl']['identityAlignment']], JSON_UNESCAPED_SLASHES)])->save();
            }
            if ($changed) {
                $this->correctArticles($changed, $owner);
                $this->locks->synchronized('seo:redirect-governance', fn () => $this->consolidateDuplicateReviews($plan['duplicates'], $owner));
            }
            $this->repairReferenceReasons($plan, $owner);
            $this->synchronizeEvidenceDates($plan, $owner);
            $current = $products->fresh();
            $active = $current->filter(fn ($product) => app(AffiliatePolicy::class)->purchase($product, $current->all())['active'])->count();

            return ['processed' => $current->count(), 'activeCtas' => $active, 'identitiesCorrected' => count($changed), 'unresolved' => array_keys($plan['unresolved']), 'urlsChanged' => 0, 'batch' => $plan['batch']];
        }, 3));
    }

    public function repairConsistency(AdminUser $owner): array
    {
        Gate::authorize('owner');
        abort_unless($owner->active && $owner->role === 'OWNER' && auth()->id() === $owner->id, 403);

        return DB::transaction(function () use ($owner): array {
            $plan = $this->plan();
            $changes = [];
            foreach ($plan['corrections'] as $id => $data) {
                $product = Product::findOrFail($id);
                abort_unless($product->title === $data['title'], 409, 'Product alignment must be complete before repairing references.');
                $changes[$id] = ['old' => $product->title, 'model' => $data['model'], 'data' => $data];
            }
            $stale = [];
            foreach (Content::where('type', 'COMPARISON')->with('products.product')->lockForUpdate()->get() as $article) {
                $tables = collect($article->blocks)->where('type', 'table');
                foreach ($article->products as $relation) {
                    if (! isset($changes[$relation->productId])) {
                        continue;
                    }
                    $title = $relation->product->title;
                    $hasRow = $tables->contains(fn ($table) => collect(data_get($table, 'rows', []))->contains(fn ($row) => data_get($row, '0') === $title));
                    if (! $hasRow || ! str_contains($article->title, $title)) {
                        $stale[] = $article->id;
                        break;
                    }
                }
            }
            if ($stale) {
                $this->correctArticles($changes, $owner, $stale);
            }
            $reasons = $stale ? $this->repairReferenceReasons($plan, $owner, $stale) : 0;

            return ['comparisonsRepaired' => $stale, 'staleReferenceReasonsRepaired' => $reasons, 'affiliateUrlsChanged' => 0];
        }, 3);
    }

    private function repairReferenceReasons(array $plan, AdminUser $owner, ?array $contentIds = null): int
    {
        $tokens = [
            'master-product-catit-airsift-litter-box' => ['folding front door'],
            'master-product-catit-fluffy-bed' => ['60cm'],
            'master-product-catit-pixi-litter-box' => ['23cm'],
            'master-product-catit-pixi-mio' => ['41390'],
            'master-product-catit-pixi-scratchers' => ['Three scratcher styles'],
            'master-product-catit-pixi-spinner' => ['Powered motion'],
            'master-product-ruffwear-dirtbag-dog-car-seat-cover' => ['belt-access zippers'],
            'master-product-ruffwear-kibble-kaddie-dog-food-carrier' => ['fold-out pour spout'],
            'master-product-zuke-s-mini-naturals-chicken-recipe' => ['6oz'],
            'master-product-zuke-s-mini-naturals-salmon-recipe' => ['6oz', 'Salmon recipe'],
            'phase2-product-petfusion-ultimate-bed' => ['Select the XL'],
            'phase2-product-midwest-icrate' => ['Two door orientations'],
            'phase2-product-sherpa-original' => ['Sherpa Original Deluxe', 'rear compression feature'],
        ];
        $count = 0;
        foreach (DB::table('ContentProduct')->whereIn('productId', array_keys($tokens))->when($contentIds !== null, fn ($query) => $query->whereIn('contentId', $contentIds))->lockForUpdate()->get() as $reference) {
            if (! collect($tokens[$reference->productId])->contains(fn ($token) => str_contains($reference->reason, $token))) {
                continue;
            }
            $replacement = $plan['corrections'][$reference->productId]['decision'];
            $this->history('affiliate-reference-history', 'Correct prior identity reference', ['by' => $owner->id, 'previous' => (array) $reference, 'nextReason' => $replacement, 'reason' => 'Remove a prior-product or prior-variant claim after authorized alignment']);
            DB::table('ContentProduct')->where('contentId', $reference->contentId)->where('productId', $reference->productId)->update(['reason' => $replacement]);
            $count++;
        }

        return $count;
    }

    private function synchronizeEvidenceDates(array $plan, AdminUser $owner): void
    {
        foreach ($plan['corrections'] as $id => $data) {
            $source = EvidenceSource::find('owner-alignment-source-'.$id);
            if (! $source || $source->verifiedAt?->format('Y-m-d') === $data['catalogEvidenceDate']) {
                continue;
            }
            $previous = $source->attributesToArray();
            $source->forceFill(['retrievedAt' => $data['catalogEvidenceDate'], 'verifiedAt' => $data['catalogEvidenceDate'], 'notes' => $data['evidenceBasis'].' Catalog evidence date: '.$data['catalogEvidenceDate'].'. Reconciled under the owner instruction; no fresh live Amazon verification or testing is claimed.'])->save();
            ProductSpec::where('productId', $id)->where('sourceId', $source->id)->update(['verifiedAt' => $data['catalogEvidenceDate']]);
            SourceReference::where('title', 'ASIN-specific catalog identity for '.$data['title'])->whereIn('url', $data['sources'])->update(['accessedAt' => $data['catalogEvidenceDate']]);
            SourceReference::where('title', 'Manufacturer reference for '.$data['title'])->update(['accessedAt' => null]);
            $audit = new AuditLog;
            $audit->forceFill(['adminId' => $owner->id, 'action' => 'affiliate_alignment_provenance_recorded', 'entity' => 'EvidenceSource', 'entityId' => $source->id, 'detail' => json_encode(['previous' => $previous, 'catalogEvidenceDate' => $data['catalogEvidenceDate'], 'reason' => 'Distinguish original catalog retrieval from later alignment; no independent verification claimed'])])->save();
        }
    }

    private function correctProduct(Product $product, array $data, AdminUser $owner): void
    {
        $brand = Brand::where('name', $data['brand'])->first();
        if (! $brand) {
            $brand = new Brand;
            $brand->forceFill(['name' => $data['brand'], 'slug' => Str::slug($data['brand']), 'status' => 'PUBLISHED', 'description' => '', 'body' => '', 'seo' => (object) ['noindex' => true]])->save();
        }
        $research = json_decode(json_encode($product->research ?: new \stdClass, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $sources = array_values(array_unique(array_filter([$data['manufacturer'], ...$data['sources']])));
        foreach (['truth', 'localMaster', 'modelFamily', 'exactVariant', 'shortVerdict', 'shortSpecialty', 'identityStatus', 'normalProductUrl', 'sourceUrls', 'verificationStatus', 'imageCandidate'] as $key) {
            unset($research[$key]);
        }
        $research = array_replace($research, ['model' => $data['model'], 'modelFamily' => $data['title'], 'exactVariant' => $data['variant'], 'sourceUrls' => $sources, 'normalProductUrl' => $data['manufacturer'] ?: '', 'shortVerdict' => $data['decision'], 'shortSpecialty' => $data['variant'], 'identityStatus' => 'CATALOG_ALIGNED', 'verificationStatus' => 'CATALOG_CORROBORATED', 'featuredCategory' => $data['category'], 'imagePresentation' => 'NO_IMAGE_CARD', 'imageWorkflow' => ['rights_status' => 'NO_IMAGE', 'image_status' => 'NO_IMAGE', 'variant_match' => 'UNRESOLVED', 'permissionEvidence' => []]]);
        $research['fullContent'] = array_replace($research['fullContent'] ?? [], ['identityState' => 'CATALOG_ALIGNED', 'selectedConfiguration' => $data['variant'], 'manufacturerCode' => $data['model'], 'sourceState' => 'SOURCE_COMPLETE_READY_FOR_EDITOR', 'imageCandidate' => null, 'affiliateState' => 'OWNER_AUTHORIZED', 'unknownFields' => ['Current price', 'Current stock', 'Live Amazon selection', 'Product image permission'], 'verifiedAt' => null, 'nonExactReason' => null]);
        $research['destinationIdentity'] = ['asin' => $data['asin'], 'model' => $data['model'], 'variant' => $data['variant'], 'basis' => $data['evidenceBasis'], 'sources' => $sources];
        $product->forceFill(['title' => $data['title'], 'brandId' => $brand->id, 'sku' => $data['model'] && ! Product::where('id', '<>', $product->id)->where('sku', $data['model'])->exists() ? $data['model'] : null, 'research' => $research, 'shortDescription' => $data['variant'], 'editorialSummary' => $data['decision'], 'description' => $data['decision'].' '.implode(' ', array_column($data['sections'], 1)), 'ourTake' => implode(' ', $data['cons']), 'specifications' => json_encode($data['facts'], JSON_UNESCAPED_UNICODE), 'features' => $data['pros'], 'pros' => $data['pros'], 'cons' => $data['cons'], 'bestFor' => $data['decision'], 'notIdealFor' => implode(' ', $data['cons']), 'mainImage' => '', 'imageAlt' => '', 'price' => null, 'oldPrice' => null, 'rating' => null, 'reviewCount' => null, 'ratingVerified' => false, 'seo' => $this->seo((array) $product->seo, $data['title'], $data['decision']), 'aeo' => (object) ['directAnswer' => $data['decision'], 'evidence' => $data['evidenceBasis']]]);
        // Shared ASINs retain independent IDs; the exact extracted ASIN is also held in destinationIdentity.
        if (! Product::where('id', '<>', $product->id)->where('amazonAsin', $data['asin'])->exists()) {
            $product->setAttribute('amazonAsin', $data['asin']);
        }
        $category = Category::where('path', $data['category'])->firstOrFail();
        DB::table('ProductCategory')->where('productId', $product->id)->update(['categoryId' => $category->id]);
        $oldSpecs = ProductSpec::where('productId', $product->id)->get();
        foreach ($oldSpecs as $spec) {
            $this->history('product-evidence-history', $product->title, ['productId' => $product->id, 'spec' => $spec->attributesToArray(), 'reason' => 'Previous identity superseded by owner-authorized destination alignment']);
            $spec->forceFill(['resolution' => 'REJECTED', 'conflictNotes' => 'Historical prior identity; excluded from current specifications after owner-authorized alignment.'])->save();
        }
        $source = new EvidenceSource;
        $source->forceFill(['id' => 'owner-alignment-source-'.$product->id, 'title' => $data['title'].' identity evidence', 'url' => $data['sources'][0] ?? $data['manufacturer'], 'sourceType' => 'RETAILER', 'publisher' => 'ASIN-specific catalog; see source links', 'status' => 'ACTIVE', 'retrievedAt' => now(), 'verifiedAt' => now(), 'notes' => $data['evidenceBasis'].' No independent Amazon selection, current price, rating or product testing is claimed.'])->save();
        foreach (['identity' => $data['title'], 'brand' => $data['brand'], 'asin' => $data['asin'], 'variant' => $data['variant'], ...$data['facts']] as $key => $value) {
            $spec = new ProductSpec;
            $spec->forceFill(['productId' => $product->id, 'specKey' => Str::snake($key), 'specValue' => $value, 'valueType' => 'string', 'sourceId' => $source->id, 'verifiedAt' => now(), 'confidence' => 0.7, 'decisionCritical' => true, 'isVolatile' => false, 'conflictStatus' => 'NONE', 'resolution' => 'ACCEPTED', 'valueState' => 'KNOWN'])->save();
        }
    }

    private function correctArticles(array $changes, AdminUser $owner, ?array $onlyIds = null): void
    {
        $products = Product::with('brand')->get()->keyBy('id');
        $reviewPaths = [];
        foreach (Content::with('products')->where('type', 'REVIEW')->get() as $review) {
            foreach ($review->products as $relation) {
                if (isset($changes[$relation->productId])) {
                    $reviewPaths[app(ContentPath::class)->path($review)] = $changes[$relation->productId]['data']['title'].' Review';
                }
            }
        }
        foreach (Content::with(['products', 'faqs', 'sources'])->when($onlyIds !== null, fn ($query) => $query->whereIn('id', $onlyIds))->orderBy('id')->lockForUpdate()->get() as $article) {
            $affected = $article->products->pluck('productId')->filter(fn ($id) => isset($changes[$id]))->values()->all();
            $original = $article->attributesToArray();
            $blocks = json_decode(json_encode($article->blocks ?: [], JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
            $primaryId = $affected[0] ?? null;
            $review = $article->type === 'REVIEW' && $primaryId;
            $comparison = $article->type === 'COMPARISON' && $primaryId;
            $recipeGuide = $article->id === 'full-family-zukes-chicken-salmon';
            if ($review || $comparison || $recipeGuide) {
                $this->revision('pages', $article, $owner, 'Owner-authorized destination content alignment');
                if ($review) {
                    $data = $changes[$primaryId]['data'];
                    $title = $data['title'].' Review';
                    $blocks = $this->reviewBlocks($data, $blocks);
                    $specialized = ['quickVerdict' => $data['decision'], 'finalVerdict' => $data['decision'], 'pros' => implode(' ', $data['pros']), 'cons' => implode(' ', $data['cons']), 'whoShouldBuy' => $data['decision'], 'whoShouldSkip' => implode(' ', $data['cons'])];
                } else {
                    $selections = $article->products->map(fn ($relation) => $products[$relation->productId]);
                    $title = $recipeGuide ? 'Zuke’s Mini Naturals Chicken: Recipe and Pack Checks' : $selections->pluck('title')->implode(' vs ').': Buying Differences';
                    $blocks = [['type' => 'callout', 'text' => $recipeGuide ? 'The two supplied links identify Chicken, not two different recipes. Do not use these links to purchase Salmon.' : 'Choose by the applicable model, fit and use case below. No head-to-head testing, overall performance winner or current price comparison is claimed.'], ['type' => 'table', 'rows' => [['Current selection', 'Model / selected scope', 'Buyer decision'], ...$selections->map(fn ($p) => [$p->title, $this->comparisonScope($p), $p->editorialSummary ?: $p->bestFor ?: 'Confirm the configuration and instructions for the intended use.'])->all()]]];
                    foreach ($selections as $selection) {
                        $blocks[] = ['type' => 'h2', 'text' => 'When to consider '.$selection->title];
                        $blocks[] = ['type' => 'paragraph', 'text' => $selection->bestFor ?: $selection->editorialSummary ?: 'Match the actual configuration and instructions to the intended job.'];
                        $blocks[] = ['type' => 'paragraph', 'text' => $selection->notIdealFor ?: 'Do not infer fit, safety or performance from the range name alone.'];
                        if (isset($changes[$selection->id])) {
                            foreach ($changes[$selection->id]['data']['sections'] as [$heading, $text]) {
                                $blocks[] = ['type' => 'h2', 'text' => $heading];
                                $blocks[] = ['type' => 'paragraph', 'text' => $text];
                            }
                        }
                    }
                    $blocks[] = ['type' => 'paragraph', 'text' => 'Check current selection, care, fit and included components before purchase. Prices, stock and merchant reviews are not asserted here. When both records identify the same model, they are not independent alternatives and should not be ranked as different products.'];
                    foreach ((array) $article->blocks as $block) {
                        if (data_get($block, 'type') === 'link') {
                            $blocks[] = (array) $block;
                        }
                    }
                    $specialized = ['quickAnswer' => $blocks[0]['text'], 'quickVerdict' => $blocks[0]['text'], 'finalVerdict' => 'Choose the configuration that fits the actual task; no unsupported performance ranking is assigned.'];
                }
                $decision = $blocks[0]['text'];
                $article->forceFill(['title' => $title, 'excerpt' => $decision, 'blocks' => $blocks, 'specialized' => $specialized, 'seo' => $this->seo((array) $article->seo, $title, $decision), 'aeo' => (object) ['directAnswer' => $decision, 'evidence' => 'Owner-authorized destination alignment, catalog identity and source-linked research; no first-hand testing'], 'reviewMethod' => 'Editorial Research']);
                foreach ($article->faqs as $index => $faq) {
                    $this->history('article-evidence-history', $article->title, ['contentId' => $article->id, 'faq' => $faq->attributesToArray()]);
                    $faq->forceFill(['question' => ['What evidence supports this selection?', 'Was this selection tested hands-on?', 'Are current price and stock independently confirmed?'][$index % 3], 'answer' => 'The article uses the linked catalog identity and applicable source documentation. It does not claim personal product testing, live Amazon selection, ratings, stock or a current price.'])->save();
                }
                foreach ($article->sources as $reference) {
                    $reference->forceFill(['title' => 'Historical research reference — prior scope: '.$reference->title])->save();
                }
                foreach ($affected as $id) {
                    $data = $changes[$id]['data'];
                    foreach (array_values(array_unique(array_filter([$data['manufacturer'], ...$data['sources']]))) as $url) {
                        $source = new SourceReference;
                        $source->forceFill(['contentId' => $article->id, 'title' => $url === $data['manufacturer'] ? 'Manufacturer reference for '.$data['title'] : 'ASIN-specific catalog identity for '.$data['title'], 'url' => $url, 'accessedAt' => now()])->save();
                    }
                }
            }
            $currentBlocks = json_decode(json_encode($article->blocks ?: [], JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
            foreach ($currentBlocks as &$block) {
                $type = $block['type'] ?? '';
                if ($type === 'link' && isset($reviewPaths[$block['url'] ?? ''])) {
                    $block['text'] = $reviewPaths[$block['url']];
                }
                if ($type === 'product' && isset($changes[$block['productId'] ?? ''])) {
                    $data = $changes[$block['productId']]['data'];
                    foreach (['pros', 'cons', 'bestFor', 'reason', 'verdict', 'comparisonValues'] as $key) {
                        if (array_key_exists($key, $block)) {
                            $block[$key] = match ($key) {
                                'pros' => $data['pros'], 'cons' => $data['cons'], 'comparisonValues' => $data['facts'], default => $data['decision']
                            };
                        }
                    }
                }
                if (! $review && ! $comparison && ! $recipeGuide && in_array($type, ['paragraph', 'callout', 'h2', 'h3', 'table', 'list'], true)) {
                    $text = json_encode($block, JSON_UNESCAPED_UNICODE);
                    foreach ($changes as $change) {
                        $aliases = array_filter([$change['old'], $change['model']]);
                        if (collect($aliases)->contains(fn ($alias) => strlen($alias) >= 8 && str_contains(mb_strtolower($text), mb_strtolower($alias)))) {
                            $block = ['type' => 'paragraph', 'text' => $change['data']['title'].': '.$change['data']['decision']];
                            break;
                        }
                    }
                }
            }
            unset($block);
            $article->setAttribute('blocks', $currentBlocks);
            if ($review || $comparison || $recipeGuide || json_encode($currentBlocks, JSON_THROW_ON_ERROR) !== json_encode($original['blocks'], JSON_THROW_ON_ERROR)) {
                if (! $review && ! $comparison && ! $recipeGuide) {
                    $this->revision('pages', $article->fresh(), $owner, 'Update affected product references only');
                }
                $production = json_decode(json_encode($article->production ?: new \stdClass), true);
                if ($review || $comparison || $recipeGuide) {
                    $production['fullContent']['identityScope'] = collect($affected)->map(fn ($id) => ['productId' => $id, 'state' => 'CATALOG_ALIGNED'])->all();
                    $production['articleCompletion']['contentHash'] = hash('sha256', json_encode($currentBlocks, JSON_THROW_ON_ERROR));
                    $production['articleCompletion']['bodyWords'] = str_word_count(implode(' ', array_map(fn ($block) => $block['text'] ?? '', $currentBlocks)));
                    $production['articleCompletion']['completedAt'] = now()->utc()->toIso8601String();
                }
                $production['destinationAlignment'] = ['batch' => 'owner-alignment-20261130', 'productIds' => $affected, 'at' => now()->utc()->toIso8601String(), 'basis' => 'Owner authorization and identified destination evidence; not independent testing'];
                $article->forceFill(['production' => $production])->save();
                $this->history('affiliate-content-alignment', $article->title, ['contentId' => $article->id, 'by' => $owner->id, 'previousTitle' => $original['title'], 'productIds' => $affected]);
            }
        }
    }

    private function comparisonScope(Product $product): string
    {
        $variant = data_get($product->research, 'exactVariant');
        $label = is_string($variant) ? $variant : data_get($variant, 'title');
        if (is_string($label) && trim($label) !== '') {
            return $label;
        }
        $model = data_get($product->research, 'model');

        return is_string($model) && trim($model) !== '' ? $model : 'Family scope; check current selection';
    }

    private function reviewBlocks(array $data, array $old): array
    {
        $blocks = [['type' => 'callout', 'text' => $data['decision']], ['type' => 'h2', 'text' => 'Selected product and evidence scope'], ['type' => 'paragraph', 'text' => 'This review concerns '.$data['title'].' in the '.$data['variant'].' selection. The identity is supported by the linked catalog evidence. This is editorial research, not a hands-on test or an independent confirmation of the live Amazon selection.'], ['type' => 'table', 'rows' => [['Field', 'Applicable selection'], ['Product', $data['title']], ['Brand', $data['brand']], ['Model', $data['model'] ?: 'Not independently established'], ['ASIN', $data['asin']], ['Variant', $data['variant']], ...collect($data['facts'])->map(fn ($value, $key) => [$key, $value])->values()->all()]], ['type' => 'h2', 'text' => 'Useful selection distinctions'], ['type' => 'list', 'items' => $data['pros']], ['type' => 'h2', 'text' => 'Limits and reasons to choose differently'], ['type' => 'list', 'items' => $data['cons']]];
        foreach ($data['sections'] as [$heading, $text]) {
            $blocks[] = ['type' => 'h2', 'text' => $heading];
            $blocks[] = ['type' => 'paragraph', 'text' => $text];
        }
        $blocks[] = ['type' => 'h2', 'text' => 'Before ordering'];
        $blocks[] = ['type' => 'paragraph', 'text' => 'Check the selected configuration in the merchant cart, including model, size, color, recipe or included kit as applicable. Catalog identity evidence is not a promise about the offer currently selected after a visitor changes options. Consult the actual use and care instructions. A missing consequential specification remains unknown rather than being inferred from another version.'];
        $blocks[] = ['type' => 'h2', 'text' => 'Images, prices and evidence limits'];
        $blocks[] = ['type' => 'paragraph', 'text' => 'Any retained generic editorial illustration is not a photograph of this exact item or proof of a test. Product photographs are used only with appropriate rights. No current Amazon price, rating, review count or availability is asserted. Manufacturer claims are not independently measured outcomes.'];
        $blocks[] = ['type' => 'h2', 'text' => 'Final buying consideration'];
        $blocks[] = ['type' => 'paragraph', 'text' => $data['decision'].' '.implode(' ', $data['cons'])];
        foreach ($old as $block) {
            if (($block['type'] ?? '') === 'link') {
                $blocks[] = $block;
            }
        }

        return $blocks;
    }

    private function consolidateDuplicateReviews(array $duplicates, AdminUser $owner): void
    {
        foreach ($duplicates as $fromId => $toId) {
            $from = Product::findOrFail($fromId);
            $to = Product::findOrFail($toId);
            $oldReview = Content::find(data_get($from->research, 'fullContent.articleId'));
            $target = Content::find(data_get($to->research, 'fullContent.articleId'));
            if (! $oldReview || ! $target || $oldReview->id === $target->id) {
                continue;
            }
            $fromPath = app(ContentPath::class)->path($oldReview);
            $toPath = app(ContentPath::class)->path($target);
            $data = ['from' => $fromPath, 'to' => $toPath, 'status' => 'ACTIVE', 'code' => 301, 'reason' => 'Owner-authorized alignment identifies the same product; preserve historical review URL with a permanent redirect.'];
            app(RedirectPolicy::class)->validate($data, null);
            $this->history('redirects', $fromPath.' → '.$toPath, $data);
            $seo = (array) $oldReview->seo;
            $seo['canonical'] = 'https://petsmartinn.com'.$toPath;
            $oldReview->forceFill(['seo' => $seo])->save();
            $research = json_decode(json_encode($from->research), true);
            $research['fullContent']['articleId'] = $target->id;
            $research['primaryPublicReview'] = $target->id;
            $from->forceFill(['research' => $research])->save();
            if (! DB::table('ContentProduct')->where('contentId', $target->id)->where('productId', $from->id)->exists()) {
                DB::table('ContentProduct')->insert(['contentId' => $target->id, 'productId' => $from->id, 'order' => 1]);
            }
        }
    }

    private function seo(array $old, string $title, string $description): array
    {
        return array_replace($old, ['title' => $title, 'h1' => $title, 'ogTitle' => $title, 'description' => Str::limit($description, 155, ''), 'ogDescription' => Str::limit($description, 155, ''), 'primaryKeyword' => mb_strtolower($title), 'schemaTypes' => ['Article']]);
    }

    private function revision(string $resource, Product|Content $model, AdminUser $owner, string $reason): void
    {
        $this->history($resource === 'products' ? 'product-revisions' : 'article-revisions', $model->title, ['contentId' => $model instanceof Content ? $model->id : null, 'productId' => $model instanceof Product ? $model->id : null, 'editedBy' => $owner->id, 'reason' => $reason, 'capturedAt' => now()->utc()->toIso8601String(), 'snapshot' => app(RecordSnapshot::class)->capture($resource, $model)]);
    }

    private function history(string $kind, string $title, array $data): void
    {
        $record = new EditorialRecord;
        $record->forceFill(['kind' => $kind, 'title' => $title, 'data' => $data])->save();
    }
}
