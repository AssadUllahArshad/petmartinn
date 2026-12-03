<?php

namespace App\Domain\Frontend;

use App\Domain\Seo\ContentPath;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Content;
use App\Models\EditorialRecord;
use App\Models\Media;
use App\Models\Product;

class PublishedCatalog
{
    public const ARCHIVES = ['/', '/reviews', '/comparisons', '/compare', '/best', '/guides', '/buying-guides', '/dogs', '/cats', '/brands', '/search', '/pet-health', '/blog'];

    public function load(): array
    {
        $pages = Content::where('status', 'PUBLISHED')->with(['author', 'sources' => fn ($q) => $q->orderBy('id'), 'faqs' => fn ($q) => $q->orderBy('order'), 'products' => fn ($q) => $q->whereHas('product', fn ($p) => $p->where('status', 'PUBLISHED')->where('isDemo', false)->where('source', '<>', 'AMAZON_MOCK'))->with('product.brand')->orderBy('productId'), 'manifest'])->orderBy('title')->get();
        $products = Product::where('status', 'PUBLISHED')->where('isDemo', false)->where('source', '<>', 'AMAZON_MOCK')->with(['brand', 'categories.category'])->orderBy('title')->get();
        $brands = Brand::where('status', 'PUBLISHED')->whereHas('products', fn ($q) => $q->where('isDemo', false)->where('source', '<>', 'AMAZON_MOCK'))->orderBy('name')->get()->reject(fn ($b) => $this->fictional($b->name))->values();
        $categories = Category::where('status', 'PUBLISHED')->orderBy('order')->get();
        $redirectedPaths = EditorialRecord::where('kind', 'redirects')->where('data->status', 'ACTIVE')->get()->mapWithKeys(fn ($record) => [data_get($record->data, 'from') => true])->all();
        $ordered = $pages->sortByDesc(fn ($c) => (bool) data_get($c->production, 'fullContent'));
        $seen = [];
        $routePaths = [];
        $pages = $ordered->filter(function ($c) use (&$seen, &$routePaths, $redirectedPaths) {
            if (str_starts_with($c->id, 'demo-')) {
                return false;
            }$path = data_get($c->production, 'fullContent.canonicalPath') ?: app(ContentPath::class)->path($c);
            if (isset($redirectedPaths[$path]) || isset($seen[$path])) {
                return false;
            }$seen[$path] = true;
            $routePaths[$c->id] = $path;

            return true;
        })->values();
        $surfaces = $categories->filter(fn ($c) => ! isset($seen[$c->path]) && $products->contains(fn ($p) => $p->categories->contains(fn ($r) => $r->category?->path === $c->path)))->map(fn ($c) => ['path' => $c->path, 'title' => $c->name, 'description' => $c->intro, 'body' => $c->body, 'kind' => in_array($c->path, ['/dogs', '/cats'], true) ? 'SPECIES_HUB' : 'CATEGORY'])->values();
        $products = $products->reject(fn ($p) => $this->fictional($p->brand?->name ?? ''))->values();
        $evidence = EditorialRecord::where('kind', 'article-image-evidence')->get()->keyBy(fn ($e) => data_get($e->data, 'mediaId'));
        $usedMedia = [];
        foreach ($pages as $page) {
            if ($page->image) {
                $usedMedia[$page->image] = true;
            }
            foreach (is_array($page->blocks) ? $page->blocks : [] as $block) {
                if (data_get($block, 'type') === 'image' && data_get($block, 'url')) {
                    $usedMedia[$block->url] = true;
                }
            }
        }
        $media = Media::whereIn('url', array_keys($usedMedia))->orderBy('id')->get()->each(function ($m) use ($evidence) {
            $m->setAttribute('provenance', $evidence->get($m->id)?->data);
        });
        $paths = array_values(array_unique([...self::ARCHIVES, ...array_values($routePaths), ...$surfaces->pluck('path')->all(), ...$brands->map(fn ($b) => '/brands/'.$b->slug)->all()]));

        return compact('pages', 'products', 'brands', 'media', 'paths', 'routePaths', 'surfaces');
    }

    public function indexable(array $frame, string $path): bool
    {
        if (! in_array($path, $frame['paths'], true) || in_array($path, ['/search', '/buying-guides', '/compare'], true) || preg_match('~^/(admin|api|go|release-preview|research|debug)(/|$)~', $path)) {
            return false;
        }
        $page = $frame['pages']->first(fn ($c) => ($frame['routePaths'][$c->id] ?? null) === $path);
        if ($page) {
            return data_get($page->seo, 'noindex') !== true;
        }
        if (str_starts_with($path, '/brands/')) {
            return $frame['products']->contains(fn ($p) => '/brands/'.$p->brand?->slug === $path);
        }
        if (in_array($path, ['/', '/reviews', '/comparisons', '/best', '/guides', '/blog', '/brands'], true)) {
            return $frame['pages']->contains(fn ($c) => data_get($c->seo, 'noindex') !== true && ! str_starts_with($c->id, 'demo-') && in_array($c->type, match ($path) {
                '/reviews' => ['REVIEW'],'/comparisons' => ['COMPARISON'],'/best','/guides' => ['HOW_TO', 'BUYING_GUIDE'],'/blog' => ['BLOG'],default => ['REVIEW', 'COMPARISON', 'HOW_TO', 'BUYING_GUIDE', 'BLOG']
            }, true));
        }

        return $frame['surfaces']->contains(fn ($s) => $s['path'] === $path && $frame['products']->contains(fn ($p) => $p->categories->contains(fn ($r) => $r->category?->path === $path)));
    }

    private function fictional(string $name): bool
    {
        return (bool) preg_match('/^(softpaw studio|trail\s*&\s*tail|whisker\s*&\s*co\.?)$/i', trim($name));
    }
}
