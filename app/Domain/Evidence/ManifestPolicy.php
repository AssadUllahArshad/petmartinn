<?php

namespace App\Domain\Evidence;

use App\Domain\Seo\ContentPath;
use App\Models\Category;
use App\Models\Content;
use App\Models\ContentAudit;
use App\Models\EvidenceSource;
use App\Models\NavigationItem;
use App\Models\PageManifest;
use App\Models\ProductSpec;
use App\Models\ProductUseCaseScore;
use App\Models\UseCase;
use Illuminate\Support\Facades\DB;

class ManifestPolicy
{
    public const ELIGIBILITY = ['intent_valid', 'data_sufficient', 'entity_distinct', 'serp_supported', 'unique_value_possible', 'fresh_enough', 'source_coverage_pass', 'duplicate_pass'];

    public const AUDIT = ['factual_pass', 'duplicate_pass', 'value_pass', 'intent_pass', 'source_pass', 'freshness_pass', 'comparison_pass', 'affiliate_disclosure_pass', 'schema_pass'];

    public const TYPES = ['PRODUCT_REVIEW' => ['REVIEW'], 'BEST_USE_CASE' => ['BEST_GUIDE', 'BUYING_GUIDE'], 'BEST_FEATURE' => ['BEST_GUIDE', 'BUYING_GUIDE'], 'BEST_SIZE' => ['BEST_GUIDE', 'BUYING_GUIDE'], 'BEST_LIFE_STAGE' => ['BEST_GUIDE', 'BUYING_GUIDE'], 'PRODUCT_VS_PRODUCT' => ['COMPARISON'], 'PRODUCT_TYPE_VS_PRODUCT_TYPE' => ['COMPARISON'], 'ALTERNATIVES' => ['ALTERNATIVES'], 'GUIDE' => ['HOW_TO', 'BUYING_GUIDE', 'ADVICE', 'BLOG', 'PAGE'], 'CATEGORY_HUB' => ['PAGE', 'BEST_GUIDE', 'BUYING_GUIDE'], 'BRAND_CATEGORY' => ['PAGE', 'BEST_GUIDE', 'BUYING_GUIDE']];

    public function __construct(private TruthPolicy $truth) {}

    public function gates(mixed $values, array $keys): bool
    {
        return collect($keys)->every(fn ($key) => data_get($values, $key) === true);
    }

    public function coverage(array $ids): bool
    {
        if (! $ids) {
            return false;
        }$sources = EvidenceSource::whereIn('id', $ids)->get();

        return $sources->count() === count(array_unique($ids)) && $sources->every(fn ($s) => $this->truth->fresh($s->verifiedAt, 365 * 86400000) && ! in_array($s->status, ['BLOCKED', 'STALE'], true));
    }

    public function meaningful(Content $content): bool
    {
        $parts = [];
        foreach (is_array($content->blocks) ? $content->blocks : [] as $b) {
            if (in_array(data_get($b, 'type'), ['paragraph', 'list', 'h2', 'h3', 'quote', 'callout'], true)) {
                $parts[] = data_get($b, 'text', '');
                foreach (data_get($b, 'items', []) as $item) {
                    $parts[] = $item;
                }
            }
        }foreach ((array) $content->specialized as $key => $value) {
            if (in_array($key, ['researchBrief', 'testingEvidence', 'showComparisonTable'], true)) {
                continue;
            }if (is_string($value)) {
                $parts[] = $value;
            } elseif (is_array($value)) {
                foreach ($value as $item) {
                    $parts[] = is_string($item) ? $item : (is_object($item) ? '[object Object]' : (string) $item);
                }
            }
        }$text = trim(implode(' ', $parts));

        return $text !== '' && count(preg_split('/\s+/u', $text)) >= 120 && ($content->type === 'PAGE' || $content->authorId);
    }

    public function unsupported(string $text): bool
    {
        $pattern = '~\b(?:we tested|hands[ -]on tested|our dogs (?:used|tried)|comfort score|durability score|safest|most durable|veterinarian[ -]recommended|vet(?:erinarian)? (?:approved|approval|recommended)|clinically proven|best overall|customer favou?rite)\b~i';
        preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$claim,$offset]) {
            $before = preg_split('/[.!?;\n]/', substr($text, 0, $offset));
            $before = end($before);
            if (! preg_match('/(?:\b(?:no|not|never|without)\s+(?:(?:a|an|any|claim(?:s)?(?: of| to be)?|verified|measured|evidence (?:of|for)|demonstrated|a promise of)\s+){0,3})$/i', $before)) {
                return true;
            }
        }

        return false;
    }

    public function stable(string $path): bool
    {
        return (bool) preg_match('~^/(?:reviews/[a-z0-9]+(?:-[a-z0-9]+)*|best/[a-z0-9-]+(?:/[a-z0-9-]+)?|compare/[a-z0-9-]+|alternatives/[a-z0-9-]+|(?:guides|buying-guides|advice|blog)/[a-z0-9-]+|brands/[a-z0-9-]+/[a-z0-9-]+|(?:dogs|cats)/[a-z0-9-]+)$~D', $path) && ! preg_match('~(?:^|[-/])20\d{2}(?:$|[-/])~', $path) && ! preg_match('/(?:price|stars|in-stock|review-count)/', $path);
    }

    public function intent(?float $overlap, bool $job, bool $products, bool $answer): string
    {
        return $job && $products && $answer || $overlap !== null && $overlap >= 70 ? 'MERGE' : ($overlap === null || $overlap >= 40 ? 'MANUAL_REVIEW' : 'LIKELY_SEPARATE');
    }

    public function blockers(PageManifest $page, array $seen = []): array
    {
        if (in_array($page->id, $seen, true)) {
            return ['Parent relationship cycle'];
        }$seen[] = $page->id;
        $out = [];
        if (! in_array($page->status, ['READY TO PUBLISH', 'PUBLISHED'], true)) {
            $out[] = 'Production review must be ready to publish before indexing';
        }if (! $this->gates($page->qualityGate, self::ELIGIBILITY)) {
            $out[] = 'All eight evidence-backed page eligibility gates must pass';
        }if (! $this->truth->fresh($page->lastVerified, 90 * 86400000)) {
            $out[] = 'Page verification is missing, future or stale';
        }if (! $this->coverage($page->sourceIds) || count(array_unique($page->sourceIds)) < 2) {
            $out[] = 'At least two verified evidence sources are required';
        }
        $content = $page->contentId ? Content::with(['products.product', 'sources'])->find($page->contentId) : null;
        if (! $content || $content->status !== 'PUBLISHED' || ! $this->meaningful($content) || ! $content->authorId) {
            $out[] = 'Link a substantive published authored article';
        }
        if ($content) {
            if (! in_array($content->type, self::TYPES[$page->pageType] ?? [], true)) {
                $out[] = 'Article type does not match the requested page family';
            }$products = $content->products;
            if ($page->pageType === 'PRODUCT_REVIEW' && (! data_get($content->specialized, 'quickVerdict') || ! count($products->first()?->product?->pros ?? []) || ! count($products->first()?->product?->cons ?? []))) {
                $out[] = 'Reviews need an authored quick verdict and defensible pros and cons';
            }
            if (str_starts_with($page->pageType, 'BEST_') && (! $page->useCaseId || ! data_get($content->aeo, 'directAnswer') || ! (data_get($content->specialized, 'howWeChose') || data_get($content->specialized, 'researchMethod') || data_get($content->specialized, 'howWeResearched')))) {
                $out[] = 'Best-for pages require a direct answer, methodology and explicit selection rules';
            }
            if (data_get($content->seo, 'canonical') && data_get($content->seo, 'canonical') !== $page->canonicalUrl) {
                $out[] = 'Article canonical conflicts with manifest';
            }$ids = array_values(array_filter([$page->entityId, $page->comparisonEntityId]));
            foreach ($ids as $id) {
                if (! $products->contains(fn ($r) => $r->productId === $id && $r->product->status === 'PUBLISHED' && ! $r->product->isDemo && $r->product->source !== 'AMAZON_MOCK')) {
                    $out[] = 'All declared products must be published, real and referenced by this article';
                }
            }
            if ($page->pageType === 'PRODUCT_REVIEW' && ! $page->entityId) {
                $out[] = 'Review requires its main product';
            }if ($page->pageType === 'PRODUCT_VS_PRODUCT' && (count($ids) !== 2 || $ids[0] === $ids[1])) {
                $out[] = 'Comparison requires two distinct products';
            }if ($content->type === 'HEALTH') {
                $out[] = 'Medical content uses the separate qualified-review workflow, not affiliate pSEO templates';
            }
            $actual = $products->filter(fn ($r) => $r->product->status === 'PUBLISHED' && ! $r->product->isDemo && $r->product->source !== 'AMAZON_MOCK');
            $need = str_starts_with($page->pageType, 'BEST_') || $page->pageType === 'PRODUCT_VS_PRODUCT' ? 2 : ($page->pageType === 'PRODUCT_REVIEW' ? 1 : 0);
            if ($actual->count() < $need) {
                $out[] = 'Not enough real published products for this page family';
            }if ($page->pageType === 'PRODUCT_REVIEW' && $products->sortBy('order')->first()?->productId !== $page->entityId) {
                $out[] = 'Review entity must be its main recommendation';
            }
            $specs = ProductSpec::whereIn('productId', $actual->pluck('productId'))->with('source')->get()->groupBy('productId');
            foreach ($actual as $p) {
                $resolved = $this->truth->resolve(($specs->get($p->productId) ?? collect())->all());
                if (count(array_filter($resolved, fn ($f) => $f['value'] !== null && ! $f['conflict'])) < 2) {
                    $out[] = 'Each recommended product needs at least two resolved verified attributes';
                }
            }
            if ($content->sources->count() < 2) {
                $out[] = 'The article must visibly cite its factual sources';
            }foreach (Content::where('status', 'PUBLISHED')->where('id', '<>', $content->id)->get(['type', 'slug', 'species', 'seo']) as $other) {
                if (app(ContentPath::class)->path($other) === $page->slug || data_get($other->seo, 'canonical') === $page->canonicalUrl) {
                    $out[] = 'Another published article owns this destination';
                    break;
                }
            }
        }
        if ($page->pageType === 'CATEGORY_HUB' && ! $page->parentId) {
            $visible = NavigationItem::where('visible', true)->whereIn('location', ['header', 'footer'])->get();
            if (! $visible->contains(fn ($n) => $n->href === $page->slug && (! $n->parentId || $visible->contains(fn ($parent) => $parent->id === $n->parentId && ! $parent->parentId && $parent->location === $n->location)))) {
                $out[] = 'A root hub requires an actual visible navigation link';
            }
        }
        if ($page->parentId) {
            $parent = PageManifest::with('content')->find($page->parentId);
            if ($parent?->contentId && $content && ! DB::table('RelatedContent')->where('fromId', $parent->contentId)->where('toId', $content->id)->exists() && ! collect($parent->content?->blocks ?? [])->contains(fn ($b) => data_get($b, 'type') === 'link' && data_get($b, 'url') === $page->slug)) {
                $out[] = 'A real published contextual parent-to-child link is required';
            }if ($parent?->indexable && $this->blockers($parent, $seen)) {
                $out[] = 'Parent is not currently index-ready';
            }if (! $parent?->indexable || $parent->content?->status !== 'PUBLISHED') {
                $out[] = 'Publish a qualified parent before indexing the child';
            }
        } elseif ($page->pageType !== 'CATEGORY_HUB') {
            $path = data_get($page->qualityGate, 'parentPath');
            $parent = $path ? Category::where('path', $path)->where('status', 'PUBLISHED')->first() : null;
            if (! $parent || ! $content || ! DB::table('ContentCategory')->where('contentId', $content->id)->where('categoryId', $parent->id)->exists()) {
                $out[] = 'Non-hub pages require a published parent and an actual category/article relationship';
            }
        }
        if (trim($page->intent) === '' || trim($page->summary) === '' || count($page->uniqueFacts) < 2) {
            $out[] = 'Provide a distinct user job, direct answer and two verified facts';
        }if ($this->unsupported(implode(' ', [$page->title, $page->h1, $page->summary, json_encode($page->uniqueFacts)]))) {
            $out[] = 'Remove unsupported testing/superiority/medical claims';
        }
        if ($page->useCaseId) {
            $method = UseCase::find($page->useCaseId);
            if (! $method) {
                $out[] = 'Use case missing';
            } else {
                $scores = ProductUseCaseScore::where('useCaseId', $method->id)->where('methodVersion', $method->methodVersion)->where('eligibilityStatus', 'eligible')->get();
                if ($scores->count() < 2) {
                    $out[] = 'At least two eligible evidence-based use-case scores are required';
                }$observations = ProductSpec::whereIn('productId', $scores->pluck('productId'))->with('source')->get()->groupBy('productId');
                foreach ($scores as $score) {
                    $current = $this->truth->score($this->truth->resolve(($observations->get($score->productId) ?? collect())->all()), $method->requirements, $method->exclusions, $method->methodVersion);
                    if (json_encode($current['evidence']) !== json_encode($score->evidence) || $current['score'] !== $score->score) {
                        $out[] = 'Use-case evidence changed; recalculate scores';
                    }
                }
            }
        }
        $audit = ContentAudit::where('pageId', $page->id)->orderByDesc('reviewedAt')->first();
        if (! $audit || ! $this->truth->fresh($audit->reviewedAt, 90 * 86400000) || ! $this->gates($audit->gates, self::AUDIT) || ! $audit->reviewerId) {
            $out[] = 'A current named quality audit must pass every required gate';
        }if ($audit && data_get($audit->evidence, '_snapshot') !== app(ManifestFingerprint::class)->calculate($page->id)) {
            $out[] = 'Page/article changed after audit; add a fresh audit';
        }

        return array_values(array_unique($out));
    }
}
