<?php

namespace App\Domain\Frontend;

use App\Domain\Evidence\PublicProductService;
use App\Domain\Evidence\TruthPolicy;
use App\Models\Product;

class ProductDiscovery
{
    public function __construct(private PublicProductService $products, private DiscoveryPolicy $policy) {}

    /** Read-only selection. Stale merchant values are masked by the shared projection. */
    public function find(array $options = []): array
    {
        $query = Product::where('status', 'PUBLISHED')->where('isDemo', false)->where('source', '<>', 'AMAZON_MOCK');
        if (array_key_exists('ids', $options)) {
            $query->whereIn('id', $options['ids']);
        }
        if ($text = $options['q'] ?? null) {
            $pattern = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $text).'%';
            $query->where(fn ($q) => $q->whereRaw('`title` LIKE ?', [$pattern])->orWhereHas('brand', fn ($b) => $b->whereRaw('`name` LIKE ?', [$pattern]))->orWhereRaw('JSON_CONTAINS(`keywords`, JSON_QUOTE(?))', [$text]));
        }
        $rows = [];
        foreach ($query->with(['verifiedSpecs.source', 'recommendations.content.products'])->orderBy('title')->get() as $p) {
            $product = $this->products->withRelations($p);
            if (! $this->policy->verifiedDiscoveryProduct($product) || collect(app(TruthPolicy::class)->resolve($p->verifiedSpecs->all(), (int) now()->valueOf()))->filter(fn ($f) => $f['value'] !== null && ! $f['conflict'])->count() < 2) {
                continue;
            }
            $config = $this->policy->discoverySettings($product['research']);
            $surface = $options['surface'] ?? null;
            $category = $options['category'] ?? null;
            $categories = $p->categories->filter(fn ($r) => $r->category?->status === 'PUBLISHED')->map(fn ($r) => $r->category->path)->all();
            if ($surface && (empty($config[$surface]) || $surface !== 'homepage' && ! collect($categories)->contains(fn ($path) => $path === '/'.$surface || str_starts_with($path, '/'.$surface.'/')))) {
                continue;
            }
            if ($category && ($config['category'] !== $category || ! in_array($category, $categories, true))) {
                continue;
            }
            $articles = $p->recommendations->map->content->filter(fn ($c) => $c && $c->status === 'PUBLISHED' && in_array($c->type, ['REVIEW', 'COMPARISON', 'BUYING_GUIDE'], true) && ($c->type === 'COMPARISON' || $c->type === 'BUYING_GUIDE' && $c->id === $config['primaryReviewId'] || $c->products->sortBy('order')->first()?->productId === $p->id))->all();
            $review = $this->policy->primaryPublicArticle($product['research'], $articles);
            if ($review) {
                $rows[] = ['product' => $product, 'review' => $review, 'settings' => $config];
            }
        }
        $collator = new \Collator('en_US');
        usort($rows, fn ($a, $b) => $a['settings']['order'] <=> $b['settings']['order'] ?: $collator->compare($a['product']['title'], $b['product']['title']));

        return array_slice($rows, 0, (int) min(200, max(1, $options['take'] ?? 100)));
    }
}
