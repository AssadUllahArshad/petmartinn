<?php

namespace App\Http\Controllers;

use App\Domain\Admin\SiteSettings;
use App\Domain\Affiliate\AlternativeService;
use App\Domain\Evidence\ManifestPolicy;
use App\Domain\Frontend\Presentation;
use App\Domain\Frontend\PublishedCatalog;
use App\Domain\SchemaAffiliate\CommercialService;
use App\Domain\Seo\ContentPath;
use App\Domain\Seo\QueryPolicy;
use App\Models\AdminUser;
use App\Models\Author;
use App\Models\EditorialRecord;
use App\Models\PageManifest;
use App\Models\Product;
use App\Models\SiteSetting;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PublicController extends Controller
{
    public function __invoke(Request $request, PublishedCatalog $catalog, Presentation $present, ?string $segments = null): Response
    {
        $path = '/'.trim($segments ?? '', '/');
        $frame = $catalog->load();
        $aliases = ['/shop' => '/best', '/shop-all' => '/best', '/products' => '/best', '/catalog' => '/best', '/dog-harnesses' => '/dogs/harnesses', '/dog-leashes' => '/dogs/leashes', '/dog-collars' => '/dogs/collars', '/dog-beds' => '/dogs/beds', '/dogs/travel' => '/dogs/car-safety', '/cats/travel' => '/cats/travel-safety'];
        $rule = EditorialRecord::where('kind', 'redirects')->where('data->from', $path)->where('data->status', 'ACTIVE')->first();
        $target = $aliases[$path] ?? $aliases[strtolower($path)] ?? data_get($rule?->data, 'to');
        if ($target) {
            return redirect($target, 301);
        }
        if (in_array($path, ['/compare', '/buying-guides'], true)) {
            return redirect($path === '/compare' ? '/comparisons' : '/guides', 301);
        }
        $lower = strtolower($path);
        if ($lower !== $path && in_array($lower, $frame['paths'], true) && preg_match('~^/(dogs|cats|brands|search)(/|$)~', $lower)) {
            return redirect($lower.($request->getQueryString() ? '?'.$request->getQueryString() : ''), 301);
        }
        if (! in_array($path, $frame['paths'], true)) {
            foreach (PageManifest::with('content')->whereHas('content', fn ($q) => $q->where('status', 'PUBLISHED'))->get() as $manifest) {
                $content = $manifest->content;
                $legacy = app(ContentPath::class)->path((object) ['type' => $content->type, 'slug' => $content->slug, 'species' => $content->species]);
                if ($legacy === $path && $manifest->slug !== $path) {
                    return redirect($manifest->slug, 301);
                }
            }
        }
        abort_unless(in_array($path, $frame['paths'], true), 404);
        if ($request->getPathInfo() !== '/' && str_ends_with($request->getPathInfo(), '/')) {
            return redirect($path.($request->getQueryString() ? '?'.$request->getQueryString() : ''), 308);
        }
        $raw = $request->server('QUERY_STRING', '');
        $kind = $path === '/search' ? 'SEARCH' : (preg_match('~^/(dogs|cats)(/|$)~', $path) ? 'TOPIC' : (in_array($path, PublishedCatalog::ARCHIVES, true) && $path !== '/' ? 'ARCHIVE' : 'OTHER'));
        if ($kind === 'TOPIC' && array_intersect(array_keys($request->query()), ['min', 'max', 'minPrice', 'maxPrice', 'price', 'rating', 'sort', 'brand', 'featured'])) {
            $query = $request->query();
            foreach (['min', 'max', 'minPrice', 'maxPrice', 'price', 'rating', 'sort', 'brand', 'featured'] as $key) {
                unset($query[$key]);
            }

            return redirect($path.($query ? '?'.http_build_query($query) : ''), 301);
        }
        $type = match ($path) {
            '/reviews' => 'REVIEW','/comparisons' => 'COMPARISON','/blog' => 'BLOG',default => null
        };
        $total = $frame['pages']->filter(fn ($c) => $type ? $c->type === $type : ($path === '/search' || in_array($c->type, ['HOW_TO', 'BUYING_GUIDE'], true)))->count();
        $queryState = $raw !== '' ? app(QueryPolicy::class)->state($path, $raw, $kind, $total) : null;
        if ($request->query('category') && ! in_array($request->query('category'), $frame['paths'], true)) {
            abort(404);
        }
        if (($queryState['status'] ?? null) === 404) {
            return response('URL state unavailable', 404, ['X-Robots-Tag' => 'noindex, follow', 'Cache-Control' => 'no-store']);
        }
        if ($queryState['redirect_target'] ?? null) {
            return redirect($queryState['redirect_target'], 301);
        }
        $string = fn ($key) => is_string($request->query($key)) ? mb_substr($request->query($key), 0, 200) : '';
        $q = $string('q');
        $query = mb_strtolower(trim($q));
        $species = $string('species');
        $category = $string('category');
        $article = $frame['pages']->first(fn ($c) => $frame['routePaths'][$c->id] === $path);
        $surface = $frame['surfaces']->firstWhere('path', $path);
        $scope = $article ? $present->scope($article) : ($surface['kind'] ?? 'ARCHIVE');
        $isTopic = $scope === 'CATEGORY';
        $isHub = $scope === 'SPECIES_HUB';
        $topics = $present->topics($frame);
        $home = $path === '/' ? $present->home($frame) : [];
        $reviews = $frame['pages']->where('type', 'REVIEW');
        $comparisons = $frame['pages']->where('type', 'COMPARISON');
        $guides = $frame['pages']->whereIn('type', ['HOW_TO', 'BUYING_GUIDE']);
        $filter = fn ($c) => (! in_array($species, ['dogs', 'cats'], true) || $c->species === $species) && $present->inCategory($c, $category);
        $selected = ($path === '/reviews' ? $reviews : (in_array($path, ['/comparisons', '/compare'], true) ? $comparisons : $guides))->filter($filter);
        $filteredComparisons = $comparisons->filter($filter);
        $filteredTopics = $topics->filter(fn ($t) => (! in_array($species, ['dogs', 'cats'], true) || $t['species'] === $species) && (! $category || $t['path'] === $category));
        $archiveTitle = $path === '/reviews' ? 'Product Reviews' : (in_array($path, ['/comparisons', '/compare'], true) ? 'Product Comparisons' : ($path === '/best' ? 'Best Product Guides' : 'Buying & Selection Guides'));
        $archiveDescription = $path === '/reviews' ? 'Documented designs, useful limitations and scoped verdicts for dogs and cats.' : (in_array($path, ['/comparisons', '/compare'], true) ? 'Side-by-side decisions based on the same buyer job, without a forced winner.' : 'Practical selection guides, documented differences and clear tradeoffs for your next product decision.');
        $brand = $frame['brands']->first(fn ($b) => '/brands/'.$b->slug === $path);
        $brandProducts = $frame['products']->where('brandId', $brand?->id);
        $brandRelated = $frame['pages']->filter(fn ($c) => $c->products->contains(fn ($r) => $r->product->brandId === $brand?->id));
        $brandCategories = $brandProducts->map(fn ($p) => $present->label($present->category($p)))->unique()->join(', ');
        $hits = $frame['pages']->filter(fn ($c) => ! in_array($present->scope($c), ['TRUST_DRAFT', 'RESEARCH_METHOD'], true) && str_contains(mb_strtolower($c->title.' '.$c->excerpt.' '.$c->products->map(fn ($r) => $r->product->title.' '.$r->product->brand?->name)->join(' ')), $query));
        $brandHits = $frame['brands']->filter(fn ($b) => str_contains(mb_strtolower($b->name), $query));
        $medical = $frame['pages']->firstWhere('id', 'full-policy-medical-review');
        $topicProducts = $frame['products']->filter(fn ($p) => $isHub ? str_starts_with($present->category($p), $path.'/') : $present->category($p) === $path);
        $ids = $topicProducts->pluck('id')->all();
        $related = fn ($c) => $c->products->contains(fn ($r) => in_array($r->productId, $ids, true));
        $topicReviews = $reviews->filter($related);
        $topicComparisons = $comparisons->filter($related);
        $topicGuides = $guides->filter(fn ($c) => $related($c) || collect($c->blocks)->contains(fn ($b) => data_get($b, 'type') === 'link' && data_get($b, 'url') === $path));
        $site = app(SiteSettings::class)->resolved(SiteSetting::find('site')?->value);
        $seo = (array) ($article?->seo ?? (object) []);
        $origin = $this->origin();
        $baseTitle = $article?->title ?? $surface['title'] ?? ($path === '/' ? ($site['defaultTitle'] ?? 'Petsmartinn') : str_replace('-', ' ', substr($path, 1)));
        $description = $seo['description'] ?? ($article?->excerpt ?: ($surface['description'] ?? ($site['defaultDescription'] ?? '')));
        $title = ($seo['title'] ?? $baseTitle).' | '.($site['siteName'] ?? 'Petsmartinn');
        $canonical = $seo['canonical'] ?? $origin.$path;
        if ($queryState && $path !== '/search') {
            $canonical = $queryState['canonical_target'] === null ? null : (! empty($seo['canonical']) ? $seo['canonical'] : $origin.$queryState['canonical_target']);
        }
        $index = $raw === '' && $catalog->indexable($frame, $path) && empty($seo['noindex']);
        $follow = empty($seo['nofollow']);
        $admin = AdminUser::find(auth()->id());
        $ownerControls = $admin?->active && in_array($admin->role, ['OWNER', 'EDITOR'], true);
        $localDevelopment = ($site['demoMode'] ?? null) === true && in_array($request->getHost(), ['127.0.0.1', 'localhost', '::1'], true) && in_array(parse_url(config('app.url'), PHP_URL_HOST), ['127.0.0.1', 'localhost', '[::1]'], true);
        $disclosure = $this->disclosure();

        $reviewAlternatives = app(AlternativeService::class)->forReview($article);

        return response()->view('public.page', compact('reviewAlternatives', 'path', 'frame', 'present', 'q', 'query', 'species', 'category', 'article', 'surface', 'scope', 'isTopic', 'isHub', 'topics', 'home', 'selected', 'filteredComparisons', 'filteredTopics', 'archiveTitle', 'archiveDescription', 'brand', 'brandProducts', 'brandRelated', 'brandCategories', 'hits', 'brandHits', 'medical', 'topicProducts', 'topicReviews', 'topicComparisons', 'topicGuides', 'site', 'seo', 'baseTitle', 'title', 'description', 'canonical', 'index', 'follow', 'ownerControls', 'localDevelopment', 'disclosure'), 200, ['Cache-Control' => 'private, no-store', ...($raw !== '' || $path === '/search' ? ['X-Robots-Tag' => 'noindex, follow'] : [])]);
    }

    public function reference(Request $request, string $slug, PublishedCatalog $catalog, Presentation $present): Response
    {
        $product = Product::with(['categories.category', 'recommendations.content.products'])->where('slug', $slug)->where('status', 'PUBLISHED')->firstOrFail();
        $reviews = $product->recommendations->map(fn ($r) => $r->content)->filter(fn ($c) => $c && $c->type === 'REVIEW' && $c->products->sortBy('order')->first()?->productId === $product->id && $c->status === 'PUBLISHED' && app(ManifestPolicy::class)->meaningful($c))->sortBy('id');
        $primary = data_get($product->research, 'primaryPublicReview');
        $review = $primary ? $reviews->firstWhere('id', $primary) : $reviews->first();
        if ($review) {
            return redirect(app(ContentPath::class)->path($review), 301);
        }
        $retired = $product->isDemo || $product->source === 'AMAZON_MOCK' || ! collect([$product->description, $product->editorialSummary, $product->ourTake, $product->bestFor, ...$product->features, ...$product->pros, ...$product->cons])->contains(fn ($value) => is_string($value) && trim($value) !== '');
        if ($retired) {
            return redirect($product->categories->first(fn ($r) => $r->category?->status === 'PUBLISHED')?->category?->path ?? '/best', 301);
        }
        $frame = $catalog->load();
        $referenceProduct = $frame['products']->firstWhere('id', $product->id);
        abort_unless($referenceProduct, 404);

        return response()->view('public.reference', [...$this->legacyData($request, $frame, $present), 'path' => '/product/'.$slug, 'referenceProduct' => $referenceProduct, 'baseTitle' => 'Product research reference', 'title' => 'Product research reference | '.(((array) (SiteSetting::find('site')?->value ?? []))['siteName'] ?? 'Petsmartinn'), 'index' => false], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function author(Request $request, string $slug, PublishedCatalog $catalog, Presentation $present): Response
    {
        $profileAuthor = Author::with(['articles' => fn ($q) => $q->where('status', 'PUBLISHED')])->where('slug', $slug)->firstOrFail();

        return response()->view('public.author', [...$this->legacyData($request, $catalog->load(), $present), 'path' => '/authors/'.$slug, 'profileAuthor' => $profileAuthor], 200, ['Cache-Control' => 'private, no-store']);
    }

    private function legacyData(Request $request, array $frame, Presentation $present): array
    {
        $site = app(SiteSettings::class)->resolved(SiteSetting::find('site')?->value);
        $baseTitle = $site['defaultTitle'] ?? 'Petsmartinn';

        return ['frame' => $frame, 'present' => $present, 'site' => $site, 'seo' => [], 'baseTitle' => $baseTitle, 'title' => $baseTitle.' | '.($site['siteName'] ?? 'Petsmartinn'), 'description' => $site['defaultDescription'] ?? '', 'canonical' => null, 'index' => empty($site['demoMode']), 'follow' => true, 'ownerControls' => false, 'localDevelopment' => false, 'disclosure' => $this->disclosure(), 'article' => null, 'topics' => $present->topics($frame), 'legacyMetadata' => true];
    }

    public function origin(): string
    {
        $url = config('app.site_url');
        $parts = parse_url($url ?? '');

        return $parts && ($parts['scheme'] ?? '') === 'https' && ! in_array($parts['host'] ?? '', ['localhost', '127.0.0.1', '[::1]'], true) ? 'https://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '') : 'https://petsmartinn.com';
    }

    private function disclosure(): ?string
    {
        $policy = app(CommercialService::class)->disclosurePolicy();

        return $policy['status'] === 'DISCLOSURE_APPROVED' ? $policy['text'] : null;
    }
}
