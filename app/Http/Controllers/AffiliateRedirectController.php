<?php

namespace App\Http\Controllers;

use App\Domain\Affiliate\AffiliatePolicy;
use App\Domain\Seo\ContentPath;
use App\Models\AdminUser;
use App\Models\AffiliateClick;
use App\Models\Content;
use App\Models\Product;
use App\Models\SiteSetting;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AffiliateRedirectController extends Controller
{
    public function __invoke(Request $request, string $productId, AffiliatePolicy $policy): Response
    {
        $product = Product::with(['brand', 'categories.category'])->where('status', 'PUBLISHED')->find($productId);
        $preview = false;
        if (! $product && app()->environment('local') && in_array($request->getHost(), ['localhost', '127.0.0.1', '::1'], true) && in_array(parse_url(config('app.url'), PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true) && AdminUser::find(auth()->id())?->active && in_array(auth()->user()->role, ['OWNER', 'EDITOR'], true) && data_get(SiteSetting::find('site')?->value, 'demoMode') === true) {
            $product = Product::with(['brand', 'categories.category'])->where('isDemo', false)->where('source', '<>', 'AMAZON_MOCK')->whereNotNull('research->fullContent')->find($productId);
            $preview = (bool) $product;
        }
        if (! $product || data_get($product->research, 'affiliateControl.disabled') === true) {
            return response('Product unavailable', 404);
        }
        $articleId = $this->label($request, 'article') ?? '';
        $article = $articleId && ! $preview ? Content::where('status', 'PUBLISHED')->whereHas('products', fn ($q) => $q->where('productId', $productId))->find($articleId) : null;
        $block = $article ? collect($article->blocks)->first(fn ($b) => data_get($b, 'type') === 'product' && data_get($b, 'productId') === $productId) : null;
        $url = data_get($block, 'affiliateUrl') ?? $product->affiliateUrl;
        $effective = $product->attributesToArray();
        $effective['primaryAffiliateUrl'] = $product->affiliateUrl;
        $effective['affiliateUrl'] = $url;
        try {
            $location = $policy->destination($url, $request->fullUrl());
        } catch (\InvalidArgumentException) {
            return response('Link unavailable', 400);
        }
        $peers = Product::where('isDemo', false)->where('source', '<>', 'AMAZON_MOCK')->when(! $preview, fn ($q) => $q->where('status', 'PUBLISHED'))->get(['id', 'title', 'affiliateUrl'])->all();
        if (! $policy->purchase($effective, $peers)['active']) {
            return response('Purchasing link unavailable', 404, ['Cache-Control' => 'no-store']);
        }
        if ($product->trackClicks && ! $preview) {
            $sourceValue = $request->query('source', '');
            $source = is_string($sourceValue) ? $sourceValue : '';
            $source = preg_match('~^/(?!/)~', $source) ? mb_substr(explode('?', $source, 2)[0], 0, 300) : null;
            $referrer = parse_url($request->header('referer', ''), PHP_URL_HOST);
            $placement = $request->query('placement');
            $ua = $request->userAgent() ?? '';
            try {
                $click = new AffiliateClick;
                $click->forceFill(['productId' => $product->id, 'productTitle' => $product->title, 'categoryNames' => $product->categories->map(fn ($r) => $r->category->name)->all(), 'brandName' => $product->brand?->name, 'merchant' => $product->merchant, 'contentId' => $article?->id, 'contentTitle' => $article?->title, 'ctaText' => data_get($block, 'cta') ?: $product->buttonText, 'trackingLabel' => data_get($block, 'trackingLabel') ?: null, 'ctaPlacement' => $article && is_string($placement) && preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $placement) ? $placement : null, 'sourcePage' => $article ? app(ContentPath::class)->path($article) : $source, 'referrer' => $referrer ? mb_substr($referrer, 0, 200) : null, 'device' => preg_match('/ipad|tablet/i', $ua) ? 'tablet' : (preg_match('/mobile|iphone|android/i', $ua) ? 'mobile' : 'desktop'), 'campaign' => $this->label($request, 'campaign'), 'utmSource' => $this->label($request, 'utm_source'), 'utmMedium' => $this->label($request, 'utm_medium'), 'utmCampaign' => $this->label($request, 'utm_campaign')])->save();
            } catch (\Throwable) {
                logger()->error('Affiliate click could not be recorded');
            }
        }

        return response('', 302, ['Location' => $location, 'Cache-Control' => $preview ? 'private, no-store' : 'no-store', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer', ...($preview ? ['Vary' => 'Cookie'] : [])]);
    }

    private function label(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) ? mb_substr($value, 0, 100) : null;
    }
}
