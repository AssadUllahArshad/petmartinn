<?php

namespace App\Domain\Amazon;

class Normalizer
{
    public function image(mixed $url): ?string
    {
        if (! is_string($url)) {
            return null;
        }$parts = parse_url($url);

        return $parts && ($parts['scheme'] ?? '') === 'https' && ! isset($parts['user'],$parts['pass']) && ! isset($parts['user']) && ! isset($parts['pass']) && in_array($parts['host'] ?? '', ['m.media-amazon.com', 'images-na.ssl-images-amazon.com', 'images-eu.ssl-images-amazon.com', 'images-fe.ssl-images-amazon.com'], true) ? $url : null;
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr($value, 0, 4096) : null;
    }

    private function number(mixed $value, float $max): int|float|null
    {
        if (! is_int($value) && ! is_float($value) && ! (is_string($value) && preg_match('/^\d+(\.\d+)?$/D', $value))) {
            return null;
        }$number = (float) $value;

        return is_finite($number) && $number >= 0 && $number <= $max ? ($number === floor($number) ? (int) $number : $number) : null;
    }

    public function item(mixed $raw, string $marketplace): ?array
    {
        $asin = $this->text(data_get($raw, 'asin'));
        $title = $this->text(data_get($raw, 'itemInfo.title.displayValue'));
        $url = $this->text(data_get($raw, 'detailPageURL'));
        if (! $asin || ! preg_match('/^[A-Z0-9]{10}$/D', $asin) || ! $title || ! $url) {
            return null;
        }$parts = parse_url($url);
        if (! $parts || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== $marketplace || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $listings = data_get($raw, 'offersV2.listings');
        $listings = is_array($listings) ? $listings : [];
        $offer = collect($listings)->first(fn ($v) => data_get($v, 'isBuyBoxWinner') === true) ?? ($listings[0] ?? []);
        $currency = $this->text(data_get($offer, 'price.money.currency'));
        $currency = $currency && preg_match('/^[A-Z]{3}$/D', $currency) ? $currency : null;
        $image = $this->image(data_get($raw, 'images.primary.large.url')) ?? $this->image(data_get($raw, 'images.primary.medium.url')) ?? $this->image(data_get($raw, 'images.primary.small.url'));
        $images = $image ? [$image] : [];
        foreach (is_array(data_get($raw, 'images.variants')) ? data_get($raw, 'images.variants') : [] as $variant) {
            $value = $this->image(data_get($variant, 'large.url')) ?? $this->image(data_get($variant, 'medium.url'));
            if ($value && ! in_array($value, $images, true)) {
                $images[] = $value;
            }
        }
        $nodes = [];
        foreach (is_array(data_get($raw, 'browseNodeInfo.browseNodes')) ? data_get($raw, 'browseNodeInfo.browseNodes') : [] as $node) {
            for ($depth = 0; $depth < 12 && data_get($node, 'id'); $depth++) {
                $id = $this->text(data_get($node, 'id'));
                $name = $this->text(data_get($node, 'contextFreeName')) ?? $this->text(data_get($node, 'displayName'));
                $rank = $this->number(data_get($node, 'salesRank'), 2147483647);
                if ($id && $name) {
                    $nodes[] = ['id' => $id, 'name' => $name, 'salesRank' => is_int($rank) && $rank > 0 ? $rank : null];
                }$node = data_get($node, 'ancestor', []);
            }
        }
        $count = $this->number(data_get($raw, 'customerReviews.count'), 2147483647);
        $features = data_get($raw, 'itemInfo.features.displayValues');

        return ['asin' => $asin, 'title' => mb_substr($title, 0, 240), 'brand' => $this->text(data_get($raw, 'itemInfo.byLineInfo.brand.displayValue')), 'image' => $image, 'images' => array_slice($images, 0, 12), 'productUrl' => 'https://'.$marketplace.'/dp/'.$asin, 'affiliateUrl' => $url, 'marketplace' => $marketplace, 'price' => data_get($offer, 'violatesMAP') === true || $currency === null ? null : $this->number(data_get($offer, 'price.money.amount'), 99999999), 'currency' => $currency, 'availability' => $this->text(data_get($offer, 'availability.type')), 'rating' => $this->number(data_get($raw, 'customerReviews.starRating.value') ?? data_get($raw, 'customerReviews.starRating.displayValue'), 5), 'reviewCount' => is_int($count) ? $count : null, 'nodes' => $nodes, 'features' => is_array($features) ? array_slice(array_values(array_filter($features, 'is_string')), 0, 20) : [], 'mock' => false, 'commissionRate' => null, 'commissionSource' => null];
    }

    public function response(mixed $raw, string $marketplace, string $operation): array
    {
        $result = data_get($raw, $operation === 'search' ? 'searchResult' : 'itemsResult');
        $errors = data_get($raw, 'errors');
        $errors = is_array($errors) ? $errors : [];
        $items = data_get($result, 'items');
        if ($errors && ! is_array($items)) {
            throw new \UnexpectedValueException('Amazon rejected the catalog request.');
        }

        return ['items' => array_values(array_filter(array_map(fn ($v) => $this->item($v, $marketplace), is_array($items) ? $items : []))), 'partialErrors' => count($errors), 'total' => $this->number(data_get($result, 'totalResultCount'), 9007199254740991)];
    }
}
