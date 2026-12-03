<?php

namespace App\Domain\Editorial;

use App\Domain\Admin\SourceSnapshot;
use App\Domain\Evidence\PublicProductService;
use App\Domain\Frontend\DiscoveryPolicy;
use App\Domain\Frontend\MediaPolicy;
use App\Domain\Frontend\ProductDiscovery;
use App\Domain\SchemaAffiliate\CommercialService;
use App\Domain\SchemaAffiliate\SchemaPolicy;
use App\Domain\Seo\ContentPath;
use App\Models\AdminUser;
use App\Models\Content;
use App\Models\Product;
use Illuminate\Support\Facades\Auth;

class PrivatePreviewService
{
    public function __construct(private CompletionPolicy $completion, private SourceSnapshot $snapshots, private PublicProductService $publicProducts, private DiscoveryPolicy $discovery) {}

    public function allowedIds(): array
    {
        $ref = $this->completion->reference();

        return array_values(array_unique([...array_keys($ref['fullContentPaths']), 'harness-draft-20261030-05', 'harness-draft-20261030-06', 'harness-draft-20261030-07', 'methodology-private-p27', ...$ref['localHarnessDraftIds'], ...array_keys($ref['walkingDraftPaths']), ...array_keys($ref['masterDraftPaths'])]));
    }

    public function canonicalPath(mixed $content): string
    {
        $ref = $this->completion->reference();
        $id = data_get($content, 'id');

        return $ref['fullContentPaths'][$id] ?? $ref['masterDraftPaths'][$id] ?? $ref['walkingDraftPaths'][$id] ?? app(ContentPath::class)->path($content);
    }

    public function productData(Product $p): array
    {
        return $this->publicProducts->withRelations($p);
    }

    public function find(string $id): ?array
    {
        $actor = AdminUser::find(Auth::id());
        if (! $actor?->active || ! in_array($id, $this->allowedIds(), true)) {
            return null;
        }
        $allowed = $this->allowedIds();
        $c = Content::with(['manifest', 'author', 'reviewer', 'sources' => fn ($q) => $q->orderBy('id'), 'faqs' => fn ($q) => $q->orderBy('order'), 'products' => fn ($q) => $q->whereHas('product', fn ($p) => $p->where('isDemo', false)->where('source', '<>', 'AMAZON_MOCK'))->with('product')->orderBy('order'), 'categories' => fn ($q) => $q->with('category')->orderBy('categoryId'), 'relatedFrom' => fn ($q) => $q->whereIn('toId', $allowed)->with('to.manifest')->orderBy('toId')])->find($id);
        if (! $c) {
            return null;
        }

        return [...$this->snapshots->scalar($c), 'manifest' => $c->manifest ? $this->snapshots->scalar($c->manifest) : null, 'author' => $c->author ? $this->snapshots->scalar($c->author) : null, 'reviewer' => $c->reviewer ? $this->snapshots->scalar($c->reviewer) : null, 'sources' => $c->sources->map(fn ($r) => $this->snapshots->scalar($r))->all(), 'faqs' => $c->faqs->map(fn ($r) => $this->snapshots->scalar($r))->all(), 'products' => $c->products->map(fn ($r) => [...$this->snapshots->scalar($r), 'product' => $this->productData($r->product)])->all(), 'categories' => $c->categories->map(fn ($r) => [...$this->snapshots->scalar($r), 'category' => $r->category ? $this->snapshots->scalar($r->category) : null])->all(), 'relatedFrom' => $c->relatedFrom->map(fn ($r) => [...$this->snapshots->scalar($r), 'to' => [...$this->snapshots->scalar($r->to), 'manifest' => $r->to->manifest ? $this->snapshots->scalar($r->to->manifest) : null]])->all()];
    }

    public function override(array $product, mixed $block): array
    {
        if (! $block) {
            return $product;
        }
        $b = (array) $block;
        foreach (['pros', 'cons', 'bestFor', 'affiliateUrl'] as $key) {
            if (array_key_exists($key, $b)) {
                $product[$key] = $b[$key];
            }
        }
        if (isset($b['cta']) && $b['cta'] !== '') {
            $product['buttonText'] = $b['cta'];
        }
        if (isset($b['comparisonValues']) && $b['comparisonValues'] !== '') {
            $product['specifications'] = $b['comparisonValues'];
        }

        return $product;
    }

    public function cta(array $product): array
    {
        return app(SchemaPolicy::class)->ctaEligibility(['product_id' => $product['id'], 'expected_product_id' => $product['id'], 'destination' => $product['affiliateUrl'] ?? null, 'context' => $product['commercialContext'] ?? null, 'rel' => 'sponsored nofollow noopener', 'text' => $product['buttonText'] ?? '', 'merchant' => $product['merchant'] ?? '']);
    }

    public function fieldTitle(string $key): string
    {
        return ucfirst(preg_replace('/([A-Z])/', ' $1', $key));
    }

    public function previewTarget(mixed $content): string
    {
        return data_get($content, 'status') !== 'PUBLISHED' ? '/admin/referral-preview/'.rawurlencode(data_get($content, 'id')) : app(ContentPath::class)->path($content);
    }

    public function display(mixed $value): string
    {
        return is_array($value) ? implode("\n", array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $value)) : (is_scalar($value) ? (string) $value : '');
    }

    public function money(mixed $value, string $currency = 'USD'): string
    {
        if ($value === null) {
            return '';
        }
        try {
            return (new \NumberFormatter('en_US', \NumberFormatter::CURRENCY))->formatCurrency((float) $value, $currency) ?: (string) $value;
        } catch (\Throwable) {
            return (string) $value;
        }
    }

    private function alternatives(array $ids): array
    {
        return app(ProductDiscovery::class)->find(['ids' => $ids, 'take' => 4]);
    }

    public function viewData(array $content): array
    {
        $c = $content;
        $blocks = is_array($c['blocks']) ? $c['blocks'] : [];
        $details = (array) $c['specialized'];
        $aeo = (array) $c['aeo'];
        $path = $this->canonicalPath($c);
        $products = array_map(fn ($r) => [...$r, 'product' => $this->override($r['product'], collect($blocks)->first(fn ($b) => data_get($b, 'type') === 'product' && data_get($b, 'productId') === $r['product']['id']))], $c['products']);
        $best = in_array($c['type'], ['BEST_GUIDE', 'BUYING_GUIDE'], true);
        $fitRows = [];
        if (data_get($c, 'manifest.useCaseId')) {
            foreach ($products as $r) {
                $fitRows[] = ['id' => $r['product']['id'], 'fit' => $this->publicProducts->liveFit($r['product']['id'], data_get($c, 'manifest.useCaseId'))];
            }
        }
        if ($best && data_get($c, 'manifest.useCaseId')) {
            $products = array_values(array_filter($products, fn ($r) => collect($fitRows)->contains(fn ($f) => $f['id'] === $r['product']['id'] && ($f['fit']['eligibilityStatus'] ?? null) === 'eligible' && $f['fit']['score'] !== null)));
            usort($products, fn ($a, $b) => (collect($fitRows)->firstWhere('id', $b['product']['id'])['fit']['score'] ?? 0) <=> (collect($fitRows)->firstWhere('id', $a['product']['id'])['fit']['score'] ?? 0));
        }
        $comparisonBlock = collect($blocks)->first(fn ($b) => data_get($b, 'type') === 'comparison');
        $comparisonProducts = $comparisonBlock ? array_values(array_filter(array_map(fn ($id) => collect($products)->first(fn ($r) => $r['product']['id'] === $id)['product'] ?? null, data_get($comparisonBlock, 'productIds', [])))) : array_column($products, 'product');
        $primary = $products[0]['product'] ?? null;
        $verifiedReview = $c['type'] === 'REVIEW' && $primary && $this->discovery->verifiedDiscoveryProduct($primary);
        $alternativeIds = $primary ? array_values(array_unique([...array_column(array_column(array_slice($products, 1), 'product'), 'id'), ...array_column($primary['relatedFrom'], 'toId')])) : [];
        $alternativeIds = array_values(array_filter($alternativeIds, fn ($id) => $id !== ($primary['id'] ?? null)));
        $alternatives = $c['type'] === 'REVIEW' ? $this->alternatives($alternativeIds) : [];
        $evidenceProducts = [];
        foreach ([...array_column($products, 'product'), ...array_column($alternatives, 'product')] as $p) {
            if ($this->discovery->verifiedDiscoveryProduct($p)) {
                $evidenceProducts[$p['id']] = $p;
            }
        }
        $faqs = [];
        foreach ([...$c['faqs'], ...(data_get($aeo, 'faqs', []) ?? [])] as $faq) {
            $question = data_get($faq, 'question');
            if (! isset($faqs[$question])) {
                $faqs[$question] = (array) $faq;
            }
        }
        $commercial = in_array($c['type'], ['BEST_GUIDE', 'REVIEW', 'COMPARISON', 'ALTERNATIVES', 'BUYING_GUIDE'], true) || count($products) > 0;
        $related = [];
        foreach ($c['relatedFrom'] as $r) {
            if ($r['to']['id'] !== $c['id'] && ! str_starts_with($r['to']['id'], 'demo-')) {
                $related[$r['to']['id']] = $r['to'];
            }
        }
        $category = data_get($c, 'categories.0.category.path');
        if ($commercial && $category) {
            $categoryMatch = fn ($q) => $q->where('status', 'PUBLISHED')->where(fn ($q) => $q->where('path', $category)->orWhere('path', 'like', $category.'/%'));
            $extra = Content::with(['author', 'manifest'])->where('status', 'PUBLISHED')->where('type', '<>', 'PAGE')->where(fn ($q) => $q->whereHas('categories.category', $categoryMatch)->orWhereHas('products.product', fn ($p) => $p->where('status', 'PUBLISHED')->whereHas('categories.category', $categoryMatch)))->orderByDesc('updatedAt')->limit(8)->get();
            foreach ($extra as $row) {
                if ($row->id !== $c['id'] && ! str_starts_with($row->id, 'demo-')) {
                    $related[$row->id] = [...$this->snapshots->scalar($row), 'manifest' => $row->manifest ? $this->snapshots->scalar($row->manifest) : null];
                }
            }
        }
        $fields = json_decode(file_get_contents(database_path('schema/editorial-fields.json')), true, 512, JSON_THROW_ON_ERROR);
        $sectionOrder = $fields['editorialFields'][$c['type']] ?? [];
        $introKeys = ['introduction', 'quickAnswer', 'quickVerdict', 'howWeChose', 'researchMethod', 'buyingCriteria'];

        return ['c' => $c, 'path' => $path, 'blocks' => $blocks, 'visibleBlocks' => $best ? array_values(array_filter($blocks, fn ($b) => data_get($b, 'type') !== 'comparison')) : $blocks, 'details' => $details, 'aeo' => $aeo, 'products' => $products, 'best' => $best, 'fitRows' => $fitRows, 'comparisonBlock' => $comparisonBlock, 'comparisonProducts' => $comparisonProducts, 'primary' => $primary, 'verifiedReview' => $verifiedReview, 'snapshot' => $c['type'] === 'REVIEW' && $primary ? $this->publicProducts->verifiedSnapshot($primary['id']) : [], 'alternatives' => $alternatives, 'evidenceProducts' => array_values($evidenceProducts), 'faqs' => array_values($faqs), 'commercial' => $commercial, 'related' => array_slice(array_values($related), 0, 6), 'cover' => app(MediaPolicy::class)->contentPhoto($c) ?: ($c['type'] === 'REVIEW' && $primary ? app(MediaPolicy::class)->productPhoto($primary) : null), 'introKeys' => $introKeys, 'sectionOrder' => $sectionOrder, 'disclosure' => app(CommercialService::class)->disclosurePolicy(), 'preview' => $this];
    }
}
