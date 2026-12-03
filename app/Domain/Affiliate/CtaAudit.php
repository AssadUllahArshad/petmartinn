<?php

namespace App\Domain\Affiliate;

use App\Domain\Frontend\PublishedCatalog;
use App\Models\Content;
use App\Models\EditorialRecord;
use App\Models\Product;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CtaAudit
{
    public function __construct(private AffiliatePolicy $policy, private AffiliateService $affiliates, private AlternativeService $alternatives, private PublishedCatalog $catalog) {}

    public function inspect(): array
    {
        return DB::transaction(function (): array {
            DB::statement('SET TRANSACTION READ ONLY');
            config(['session.driver' => 'array', 'cache.default' => 'array']);
            $products = Product::with(['brand', 'categories.category', 'recommendations.content'])->where('isDemo', false)->where('source', '<>', 'AMAZON_MOCK')->orderBy('title')->get();
            $frame = $this->catalog->load();
            $peers = $frame['products']->all();
            $indexed = $products->keyBy('id');
            $observations = [];
            $routes = [];
            $failures = [];
            $paths = array_values(array_unique([...$frame['paths'], ...$products->map(fn ($p) => '/product/'.$p->slug)->all(), '/shop', '/products', '/catalog', '/search?q=catit', '/reviews?species=cats']));
            foreach ($paths as $path) {
                $request = Request::create(rtrim(config('app.url'), '/').$path, 'GET');
                $response = app(Kernel::class)->handle($request);
                $status = $response->getStatusCode();
                $routes[] = ['path' => $path, 'status' => $status, 'redirect' => $response->headers->get('Location')];
                if ($status !== 200) {
                    if ($status >= 400) {
                        $failures[] = ['path' => $path, 'status' => $status];
                    }

                    continue;
                }
                $article = $frame['pages']->first(fn ($p) => ($frame['routePaths'][$p->id] ?? null) === explode('?', $path, 2)[0]);
                $doc = new \DOMDocument;
                $previous = libxml_use_internal_errors(true);
                $doc->loadHTML('<?xml encoding="utf-8" ?>'.$response->getContent());
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
                $xpath = new \DOMXPath($doc);
                foreach ($xpath->query('//*[@data-card="PRODUCT" and @data-product-id] | //*[@data-purchase-product and not(ancestor::*[@data-card="PRODUCT"])]') as $node) {
                    $id = $node->getAttribute('data-product-id') ?: $node->getAttribute('data-purchase-product');
                    $product = $indexed->get($id);
                    if (! $product) {
                        continue;
                    }
                    $card = $node->hasAttribute('data-product-id');
                    $effective = $product->attributesToArray();
                    $block = $article && ! $card ? collect($article->blocks)->first(fn ($b) => data_get($b, 'type') === 'product' && data_get($b, 'productId') === $id) : null;
                    foreach (['affiliateUrl', 'merchant', 'buttonText'] as $key) {
                        if (data_get($block, $key) !== null) {
                            $effective[$key] = data_get($block, $key);
                        }
                    }
                    $expected = $this->policy->purchase($effective, $peers);
                    $anchors = $xpath->query('.//a[contains(concat(" ", normalize-space(@class), " "), " purchase-button ")]', $node);
                    $actual = $anchors->length > 0;
                    $href = $actual ? $anchors->item(0)->getAttribute('href') : null;
                    $query = [];
                    parse_str((string) parse_url($href ?? '', PHP_URL_QUERY), $query);
                    $targetCorrect = ! $actual || parse_url($href, PHP_URL_PATH) === '/go/'.$id && ($card ? empty($query['article']) : (! $article || ($query['article'] ?? null) === $article->id));
                    $mismatch = $actual !== $expected['active'] || ! $targetCorrect;
                    $read = $xpath->query('.//a[contains(concat(" ", normalize-space(@class), " "), " rp-read ")]', $node);
                    $observations[] = ['productId' => $id, 'path' => $path, 'articleId' => $article?->id, 'component' => $card ? 'PRODUCT_CARD' : 'ARTICLE_OR_REFERENCE_PANEL', 'expectedActive' => $expected['active'], 'surface' => $path === '/' ? 'HOMEPAGE' : (str_starts_with($path, '/brands/') ? 'BRAND_GRID' : (str_starts_with($path, '/product/') ? 'LEGACY_PRODUCT_REFERENCE' : ($card ? 'CATEGORY_OR_SPECIES_GRID' : ($article?->type ?? 'OTHER')))), 'actualActive' => $actual, 'href' => $href, 'expectedDestination' => $effective['affiliateUrl'], 'expectedState' => $expected['state'], 'destinationIdentityCorrect' => $targetCorrect, 'technicalMismatch' => $mismatch, 'discrepancy' => $mismatch ? ($actual !== $expected['active'] ? 'Rendered visibility differs from current policy' : 'CTA product/article binding is wrong') : 'NONE', 'readAction' => $read->length ? $read->item(0)->textContent : null, 'unavailableMessage' => str_contains($node->textContent, 'A purchasing link for this product is currently unavailable.')];
                }
                $expectedAlternatives = $this->alternatives->forReview($article);
                foreach ($xpath->query('//*[@data-alternative-product]') as $node) {
                    $id = $node->getAttribute('data-alternative-product');
                    $entry = $expectedAlternatives->firstWhere('id', $id);
                    if (! $entry || $xpath->query('ancestor::*[@data-card="PRODUCT"]', $node)->length > 0) {
                        $failures[] = ['path' => $path, 'alternativeId' => $id, 'reason' => 'Alternative outside approved review-only scope'];
                    }
                }
                foreach ($expectedAlternatives as $entry) {
                    if (! $xpath->query('//*[@data-alternative-product="'.$entry->id.'"]')->length) {
                        $failures[] = ['path' => $path, 'alternativeId' => $entry->id, 'reason' => 'Approved review alternative missing'];
                    }
                }
            }
            $rows = [];
            foreach ($products as $product) {
                $mapping = $this->affiliates->mapping($product);
                $decision = $this->policy->purchase($product, $peers);
                $seen = array_values(array_filter($observations, fn ($x) => $x['productId'] === $product->id));
                $mismatches = array_values(array_filter($seen, fn ($x) => $x['technicalMismatch']));
                $config = EditorialRecord::where('kind', AlternativeService::KIND)->where('data->productId', $product->id)->orderBy('id')->get();
                $eligible = $config->filter(fn ($entry) => $this->alternatives->eligible($entry));
                $boundOwner = $decision['match'] === 'OWNER_CONFIRMED' && data_get($product->research, 'affiliateControl.match.productId') === $product->id && data_get($product->research, 'affiliateControl.match.url') === $product->affiliateUrl;
                $reasons = $decision['reasons'];
                if (data_get($product->research, 'affiliateControl.disabled') === true) {
                    $reasons[] = 'Explicit saved owner hold';
                }
                if (in_array(data_get($product->research, 'affiliateControl.verification.state'), ['WRONG_PRODUCT', 'WRONG_VARIANT', 'SUSPECTED_CONFLICT'], true)) {
                    $reasons[] = 'Saved owner conflict decision blocks the primary CTA';
                }
                $flags = [];
                if ($boundOwner && $decision['active']) {
                    $flags[] = 'Exact affiliate destination approved and working locally';
                }
                if ($mismatches) {
                    $flags[] = 'Saved link incorrectly rendered by a technical defect';
                }
                if ($mapping['state'] === 'CATALOG_CORROBORATED') {
                    $flags[] = 'Catalog-corroborated product; exact variant verification pending';
                }
                if ($mapping['state'] === 'WRONG_PRODUCT') {
                    $flags[] = 'Wrong product destination';
                }
                if ($mapping['state'] === 'WRONG_VARIANT') {
                    $flags[] = 'Wrong variant destination';
                }
                if (! $decision['active']) {
                    $flags[] = 'Primary CTA held by saved policy';
                }
                if ($eligible->isNotEmpty()) {
                    $flags[] = 'Approved alternative available';
                }
                if ($config->contains(fn ($entry) => ! $this->alternatives->eligible($entry))) {
                    $flags[] = 'Alternative awaiting verification or deliberately disabled';
                }
                if (! $boundOwner && $eligible->isEmpty()) {
                    $flags[] = 'No owner-verified purchasing destination';
                }
                $primary = $product->recommendations->firstWhere('contentId', data_get($product->research, 'fullContent.articleId')) ?? $product->recommendations->first();
                $state = $mapping['state'];
                $ownerAction = (! $boundOwner && $eligible->isEmpty()) || in_array($state, ['WRONG_PRODUCT', 'WRONG_VARIANT', 'SUSPECTED_CONFLICT'], true);
                $rows[] = ['name' => $product->title, 'productId' => $product->id, 'slug' => $product->slug, 'brand' => $product->brand?->name, 'model' => data_get($mapping, 'evidence.websiteManufacturerModel') ?: data_get($product->research, 'model') ?: 'Not recorded', 'requiredVariant' => data_get($mapping, 'evidence.websiteVariant') ?: 'Not recorded; owner must select scope', 'affiliateUrl' => $product->affiliateUrl, 'storedAsin' => $product->amazonAsin, 'extractedAsin' => $this->policy->asin($product->affiliateUrl) ?: null, 'resolvedAsin' => null, 'trackingIds' => $this->policy->tags($product->affiliateUrl), 'verificationStatus' => $state, 'ownerExactMatchApproval' => $boundOwner, 'explicitHold' => data_get($product->research, 'affiliateControl.disabled') === true, 'holdStatus' => $decision['state'], 'expectedActive' => $decision['active'], 'actualActive' => count(array_filter($seen, fn ($x) => $x['actualActive'])) > 0, 'actualStatus' => $seen ? (count(array_filter($seen, fn ($x) => $x['actualActive'])) > 0 ? ($mismatches ? 'ACTIVE_WITH_DISCREPANCIES' : 'ACTIVE') : ($mismatches ? 'INACTIVE_WITH_DISCREPANCIES' : 'INACTIVE_AS_REQUIRED')) : 'NOT_OBSERVED', 'priority' => $decision['active'] && in_array($mapping['state'], ['WRONG_PRODUCT', 'WRONG_VARIANT', 'SUSPECTED_CONFLICT'], true) ? 'P0 ACTIVE MAPPING CONFLICT' : (! $decision['active'] ? 'P1 POLICY-HELD DESTINATION' : (! $boundOwner ? 'P2 IDENTITY VERIFICATION PENDING' : 'P3 VERIFIED MONITOR')), 'holdCause' => $decision['active'] ? 'NONE' : (data_get($product->research, 'affiliateControl.disabled') === true ? 'EXPLICIT_OWNER_HOLD' : (in_array(data_get($product->research, 'affiliateControl.verification.state'), ['WRONG_PRODUCT', 'WRONG_VARIANT', 'SUSPECTED_CONFLICT'], true) ? 'SAVED_OWNER_CONFLICT' : 'MAPPING_GUARDS')), 'observations' => count($seen), 'publicPaths' => array_values(array_unique(array_column($seen, 'path'))), 'technicalDiscrepancies' => $mismatches, 'inactiveReasons' => array_values(array_unique($reasons)), 'classifications' => $flags, 'mappingEvidence' => data_get($mapping, 'evidence.finding'), 'evidenceScope' => data_get($mapping, 'evidenceCurrent') ? 'Prior audit evidence bound to the same saved URL; not a fresh Amazon listing verification' : 'Prior audit URL differs; new destination requires verification', 'priorCatalogDestination' => data_get($mapping, 'evidence.destinationName'), 'sharedAsinProducts' => $products->filter(fn ($peer) => $peer->id !== $product->id && $this->policy->asin($product->affiliateUrl) !== '' && $this->policy->asin($peer->affiliateUrl) === $this->policy->asin($product->affiliateUrl))->map(fn ($peer) => ['id' => $peer->id, 'name' => $peer->title])->values()->all(), 'manufacturerReferences' => data_get($mapping, 'evidence.manufacturerReferences', []), 'proposedCandidates' => $mapping['proposedCandidates'], 'alternatives' => $config->map(fn ($entry) => ['id' => $entry->id, 'name' => data_get($entry->data, 'name'), 'verificationStatus' => data_get($entry->data, 'verificationStatus'), 'ownerApproved' => data_get($entry->data, 'ownerApproved') === true, 'enabled' => data_get($entry->data, 'enabled') === true, 'eligible' => $this->alternatives->eligible($entry)])->all(), 'approvedAlternatives' => $eligible->count(), 'ownerConfirmationRequired' => $ownerAction, 'recommendedAction' => $mismatches ? 'Repair the evidenced component mismatch without changing destination or approval.' : ($boundOwner ? 'Retain current owner-confirmed destination and monitor its chosen variant.' : (data_get($mapping, 'evidence.recommendedAction') ?: 'Verify this exact saved Amazon US destination against brand/model and required variant; record an owner decision.')), 'adminUrl' => rtrim(config('app.url'), '/').'/admin/affiliate-links?product='.rawurlencode($product->id), 'reviewPath' => $primary?->content ? ($frame['routePaths'][$primary->contentId] ?? null) : null];
            }
            usort($rows, fn ($a, $b) => strcmp($a['priority'], $b['priority']) ?: strcmp($a['name'], $b['name']));
            $summary = ['productsChecked' => count($rows), 'activePrimaryCtas' => count(array_filter($rows, fn ($r) => $r['expectedActive'])), 'inactivePrimaryCtas' => count(array_filter($rows, fn ($r) => ! $r['expectedActive'])), 'technicallyIncorrectProductStates' => count(array_filter($rows, fn ($r) => count($r['technicalDiscrepancies']) > 0)), 'technicalComponentMismatches' => count(array_filter($observations, fn ($r) => $r['technicalMismatch'])), 'wrongProductMappings' => count(array_filter($rows, fn ($r) => $r['verificationStatus'] === 'WRONG_PRODUCT')), 'variantConflicts' => count(array_filter($rows, fn ($r) => $r['verificationStatus'] === 'WRONG_VARIANT')), 'suspectedConflicts' => count(array_filter($rows, fn ($r) => $r['verificationStatus'] === 'SUSPECTED_CONFLICT')), 'verificationPendingMappings' => count(array_filter($rows, fn ($r) => $r['verificationStatus'] === 'VERIFICATION_PENDING')), 'catalogCorroborated' => count(array_filter($rows, fn ($r) => $r['verificationStatus'] === 'CATALOG_CORROBORATED')), 'exactOwnerApprovedPrimary' => count(array_filter($rows, fn ($r) => $r['ownerExactMatchApproval'] && $r['expectedActive'])), 'approvedAlternatives' => array_sum(array_column($rows, 'approvedAlternatives')), 'productsRequiringOwnerAction' => count(array_filter($rows, fn ($r) => $r['ownerConfirmationRequired'])), 'activeMappingsWithConflictFindings' => count(array_filter($rows, fn ($r) => $r['expectedActive'] && in_array($r['verificationStatus'], ['WRONG_PRODUCT', 'WRONG_VARIANT', 'SUSPECTED_CONFLICT'], true))), 'publicRoutesAudited' => count($routes), 'renderedPurchasingComponents' => count($observations), 'routeOrAlternativeFailures' => count($failures), 'originalProductRows' => Product::count(), 'contentRows' => Content::count(), 'primaryClickRows' => DB::table('AffiliateClick')->count()];

            return ['checkedAt' => now()->utc()->toIso8601String(), 'summary' => $summary, 'products' => $rows, 'components' => $observations, 'routes' => $routes, 'failures' => $failures, 'limits' => ['Read-only snapshot and actual Laravel HTTP-kernel HTML, anonymous session, no /go or external merchant requests.', 'Active means existing local policy eligibility, not independently verified product identity or live Amazon stock.', 'Alternatives remain review-only; archives and search use editorial discovery links intentionally.', 'Every listed URL and tag is the current saved value; no approval or replacement is performed.']];
        });
    }
}
