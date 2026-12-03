<?php

namespace App\Domain\Release;

use App\Domain\Admin\SourceSnapshot;
use App\Models\Content;
use App\Models\EditorialRecord;
use App\Models\Media;
use App\Models\Product;

class ProjectionService
{
    public function __construct(private ReleasePolicy $policy, private SourceSnapshot $snapshots) {}

    public function load(bool $includeLocalExpansion = false): array
    {
        $paths = $this->policy->reference()[$includeLocalExpansion ? 'localPaths' : 'paths'];
        $rows = Content::whereIn('id', array_keys($paths))->with(['sources' => fn ($q) => $q->orderBy('id'), 'author', 'faqs' => fn ($q) => $q->orderBy('order'), 'products' => fn ($q) => $q->orderBy('productId')->with('product.brand')])->orderBy('title')->get();
        $products = Product::where('isDemo', false)->where('source', '<>', 'AMAZON_MOCK')->whereRaw('JSON_EXTRACT(`research`, \'$.fullContent\') IS NOT NULL AND JSON_EXTRACT(`research`, \'$.fullContent\') <> \'null\'')->with(['brand', 'categories.category'])->orderBy('title')->get();
        $media = Media::orderBy('id')->get();
        $evidence = EditorialRecord::where('kind', 'article-image-evidence')->get();
        $real = $products->filter(fn ($p) => $p->brand && ! $this->policy->fictionalBrand($p->brand->name) && ($includeLocalExpansion || (! data_get($p->research, 'phase2') && ! data_get($p->research, 'phase3b'))))->values();
        $pages = $rows->filter(fn ($c) => data_get($c->production, 'fullContent.sourceState') === 'SOURCE_COMPLETE_READY_FOR_EDITOR' && data_get($c->production, 'fullContent.canonicalPath') === $paths[$c->id])->values();
        $pageData = $pages->map(fn ($c) => [...$this->snapshots->scalar($c), 'sources' => $c->sources->map(fn ($s) => $this->snapshots->scalar($s))->all(), 'author' => $c->author ? $this->snapshots->scalar($c->author) : null, 'faqs' => $c->faqs->map(fn ($f) => $this->snapshots->scalar($f))->all(), 'products' => $c->products->map(fn ($r) => [...$this->snapshots->scalar($r), 'product' => [...$this->snapshots->scalar($r->product), 'brand' => $r->product->brand ? $this->snapshots->scalar($r->product->brand) : null]])->all()])->all();
        $productData = $real->map(fn ($p) => [...$this->snapshots->scalar($p), 'brand' => $this->snapshots->scalar($p->brand), 'categories' => $p->categories->map(fn ($r) => [...$this->snapshots->scalar($r), 'category' => $r->category ? $this->snapshots->scalar($r->category) : null])->all()])->all();
        $brands = [];
        foreach ($real as $p) {
            $brands[$p->brand->id] = $this->snapshots->scalar($p->brand);
        }
        $used = [];
        foreach ($rows as $c) {
            if ($c->image) {
                $used[$c->image] = true;
            }
            foreach (is_array($c->blocks) ? $c->blocks : [] as $block) {
                if (data_get($block, 'type') === 'image') {
                    $used[data_get($block, 'url', '')] = true;
                }
            }
        }
        $mediaData = $media->filter(fn ($m) => isset($used[$m->url]))->map(function ($m) use ($evidence) {
            $e = $evidence->first(fn ($e) => data_get($e->data, 'mediaId') === $m->id);

            return [...$this->snapshots->scalar($m), 'provenance' => $e?->data];
        })->values()->all();

        return ['pages' => $pageData, 'products' => $productData, 'brands' => array_values($brands), 'media' => $mediaData];
    }

    public function pageScope(mixed $page): string
    {
        return (string) data_get($page, 'production.fullContent.scope', 'undefined');
    }

    public function productCategory(mixed $product): string
    {
        $primary = collect(data_get($product, 'categories', []))->first(fn ($r) => data_get($r, 'primary'));

        return (string) (data_get($product, 'research.featuredCategory') ?: data_get($primary, 'category.path', ''));
    }

    public function productTarget(mixed $product, array $data): string
    {
        $id = data_get($product, 'research.fullContent.articleId');

        return data_get($product, 'research.fullContent.sourceState') === 'SOURCE_COMPLETE_READY_FOR_EDITOR' && collect($data['pages'])->contains(fn ($p) => data_get($p, 'id') === $id) ? ($this->policy->reference()['localPaths'][$id] ?? '') : $this->productCategory($product).'#crag-research';
    }

    public function projectedPath(mixed $page): string
    {
        return data_get($page, 'production.fullContent.canonicalPath') ?: ($this->policy->reference()['localPaths'][data_get($page, 'id')] ?? '');
    }

    public function fingerprint(array $entry, array $data, ?string $origin): string
    {
        return $this->fingerprintFromCorpus($entry, $this->corpusHash($data), $origin);
    }

    public function corpusHash(array $data): string
    {
        return hash('sha256', $this->snapshots->json($data));
    }

    public function fingerprintFromCorpus(array $entry, string $corpusHash, ?string $origin): string
    {
        return hash('sha256', $this->snapshots->json(['entry' => $entry, 'origin' => $origin, 'corpusHash' => $corpusHash]));
    }
}
