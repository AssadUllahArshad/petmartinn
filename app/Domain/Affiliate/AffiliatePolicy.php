<?php

namespace App\Domain\Affiliate;

use App\Domain\Editorial\ContentBlocks;

class AffiliatePolicy
{
    public function __construct(private MappingSafety $mappingSafety) {}

    public const AMAZON = ['amazon.com', 'amazon.ca', 'amazon.com.mx', 'amazon.com.br', 'amazon.co.uk', 'amazon.de', 'amazon.fr', 'amazon.it', 'amazon.es', 'amazon.nl', 'amazon.se', 'amazon.pl', 'amazon.com.be', 'amazon.ie', 'amazon.co.jp', 'amazon.in', 'amazon.com.au', 'amazon.sg', 'amazon.ae', 'amazon.sa', 'amazon.com.tr', 'amazon.eg', 'amazon.co.za'];

    public function valid(string $url, string $merchant): bool
    {
        if (! $url || $url !== trim($url) || preg_match('/\s|\\\\/u', $url) || strlen($url) > 4096) {
            return false;
        }$parts = parse_url($url);
        if (! $parts || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) && $parts['port'] !== 443) {
            return false;
        }

        return strtolower(trim($merchant)) === 'amazon' ? $this->amazon($url) : trim($merchant) !== '';
    }

    public function amazon(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return in_array($host, ['amzn.to', 'a.co'], true) || collect(self::AMAZON)->contains(fn ($domain) => $host === $domain || str_ends_with($host, '.'.$domain));
    }

    public function asin(string $url): string
    {
        preg_match('~/(?:dp|gp/product)/([A-Z0-9]{10})(?:/|$)~i', (string) parse_url($url, PHP_URL_PATH), $matches);

        return strtoupper($matches[1] ?? '');
    }

    public function destination(string $url, ?string $requestUrl = null): string
    {
        if (! app(ContentBlocks::class)->safeUrl($url)) {
            throw new \InvalidArgumentException('Invalid affiliate destination');
        }
        $host = fn ($url) => preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
        $own = ['petsmartinn.com'];
        foreach ([config('app.site_url'), $requestUrl] as $origin) {
            if ($origin) {
                $own[] = $host($origin);
            }
        }
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (preg_match('/%(?![a-f0-9]{2})/i', $path) || ! mb_check_encoding(rawurldecode($path), 'UTF-8')) {
            throw new \InvalidArgumentException('Invalid destination encoding');
        }
        if (in_array($host($url), $own, true) && preg_match('~^/go(?:/|$)~i', rawurldecode($path))) {
            throw new \InvalidArgumentException('Affiliate redirect loop');
        }

        return $url;
    }

    public function status(mixed $product): string
    {
        $url = data_get($product, 'affiliateUrl', '');
        if (! $url) {
            return 'AFFILIATE LINK NEEDED';
        }if (! $this->valid($url, data_get($product, 'merchant', ''))) {
            return 'INVALID URL';
        }

        return data_get($product, 'research.affiliateControl.disabled') === true ? 'DISABLED' : 'ACTIVE';
    }

    public function purchase(mixed $product, array $peers = []): array
    {
        $url = data_get($product, 'affiliateUrl', '');
        $merchant = $this->amazon($url) ? 'Amazon' : data_get($product, 'merchant', '');
        $control = data_get($product, 'research.affiliateControl');
        $verification = data_get($control, 'verification');
        $ownerBlocked = in_array(data_get($verification, 'state'), ['WRONG_PRODUCT', 'WRONG_VARIANT', 'SUSPECTED_CONFLICT'], true);
        $confirmed = data_get($control, 'match.confirmed') === true && data_get($control, 'match.productId') === data_get($product, 'id') && data_get($control, 'match.url') === $url;
        $authorized = $this->mappingSafety->ownerAuthorizedAligned($product);
        $confirmed = $confirmed || $authorized;
        $base = ['merchant' => $merchant, 'asin' => '', 'availability' => 'NOT_VERIFIED'];
        if (! $url) {
            return ['active' => false, 'state' => 'MISSING', 'match' => 'MISSING', 'reasons' => ['No saved destination'], ...$base];
        }
        if (! $this->valid($url, $merchant)) {
            return ['active' => false, 'state' => 'INVALID', 'match' => 'INVALID', 'reasons' => ['Invalid HTTPS destination'], ...$base];
        }
        try {
            $this->destination($url);
        } catch (\InvalidArgumentException) {
            return ['active' => false, 'state' => 'INVALID', 'match' => 'INVALID', 'reasons' => ['Invalid or looping destination'], ...$base];
        }
        $conflict = $this->mappingSafety->conflict($product);
        $reasons = $conflict ? ['Unresolved '.$conflict.' mapping; exact owner verification required'] : [];
        $parts = parse_url($url);
        $short = in_array(strtolower($parts['host']), ['amzn.to', 'a.co'], true);
        $path = $parts['path'] ?? '';
        $asin = $this->asin($url);
        if ($short && str_replace('/', '', $path) === '') {
            $reasons[] = 'Amazon destination has no short-link identifier';
        }
        if ($this->amazon($url) && ! $asin && ! $short) {
            $reasons[] = 'Amazon destination is not an exact product or supported short link';
        }
        if (data_get($product, 'amazonAsin') && $asin && data_get($product, 'amazonAsin') !== $asin) {
            $reasons[] = 'Saved ASIN and URL ASIN disagree';
        }
        $decoded = $path;
        if (preg_match('/%(?![a-f0-9]{2})/i', $path) || ! mb_check_encoding(rawurldecode($path), 'UTF-8')) {
            $reasons[] = 'Invalid destination encoding';
        } else {
            $decoded = rawurldecode($path);
        }
        $slug = preg_split('~/(?:dp|gp/product)/~i', $decoded)[0];
        $title = strtolower(data_get($product, 'title', ''));
        foreach (['WESTERN-HOME', 'URPOWER', 'PHOEPET', 'Kurgo'] as $brand) {
            if (str_contains(strtolower($slug), strtolower($brand)) && ! str_contains($title, str_replace('-', ' ', strtolower($brand)))) {
                $reasons[] = 'URL text names a different brand; confirm the exact product';
                break;
            }
        }
        if ($asin && collect($peers)->contains(fn ($peer) => data_get($peer, 'id') !== data_get($product, 'id') && $this->asin(data_get($peer, 'affiliateUrl', '')) === $asin && data_get($peer, 'title') !== data_get($product, 'title'))) {
            $reasons[] = 'ASIN is shared by different catalog products; confirm model and variant';
        }
        $hard = collect($reasons)->contains(fn ($reason) => str_starts_with($reason, 'Amazon destination') || str_starts_with($reason, 'Saved ASIN') || str_starts_with($reason, 'Invalid destination'));
        $needsReview = $conflict !== null || $hard || (! $confirmed && count($reasons) > 0);
        $disabled = data_get($control, 'disabled') === true || $ownerBlocked || data_get($product, 'isDemo') === true || data_get($product, 'source') === 'AMAZON_MOCK';

        return ['active' => ! $disabled && ! $needsReview, 'state' => $disabled ? 'DISABLED' : ($needsReview ? 'REVIEW_REQUIRED' : 'ACTIVE'), 'match' => $authorized ? 'OWNER_AUTHORIZED' : ($confirmed ? 'OWNER_CONFIRMED' : ($needsReview ? 'REVIEW_REQUIRED' : 'OWNER_SUPPLIED')), 'reasons' => $reasons, 'merchant' => $merchant, 'asin' => $asin, 'availability' => 'NOT_VERIFIED'];
    }

    public function tags(string $url): array
    {
        $query = parse_url($url, PHP_URL_QUERY) ?? '';
        $values = [];
        foreach (explode('&', $query) as $part) {
            [$key,$value] = array_pad(explode('=', $part, 2), 2, '');
            if (urldecode($key) === 'tag') {
                $values[] = urldecode($value);
            }
        }

        return $values;
    }

    public function replacement(string $old, string $new, bool $approved, bool $trackingApproved): void
    {
        if ($old === $new) {
            return;
        }if ($old && ! $approved) {
            throw new \InvalidArgumentException('Explicit approval is required to replace or clear an existing affiliate URL.');
        }if ($old && $this->tags($old) !== $this->tags($new) && ! $trackingApproved) {
            throw new \InvalidArgumentException('Tracking parameters differ. Explicitly approve this tracking change or preserve the original tracking ID.');
        }
    }

    public function priority(string $state, bool $active): int
    {
        return ['WRONG_PRODUCT' => 0, 'WRONG_VARIANT' => 1, 'SUSPECTED_CONFLICT' => 2][$state] ?? ($active ? 3 : ($state === 'VERIFICATION_PENDING' ? 4 : ($state === 'CATALOG_CORROBORATED' ? 5 : 6)));
    }

    public function cta(mixed $product): string
    {
        $text = data_get($product, 'buttonText', '');

        return $text && ! preg_match('/^buy now$/i', trim($text)) ? $text : (strtolower(trim(data_get($product, 'merchant', ''))) === 'amazon' ? 'Check on Amazon' : 'View merchant');
    }
}
