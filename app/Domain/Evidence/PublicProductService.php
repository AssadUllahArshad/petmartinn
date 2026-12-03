<?php

namespace App\Domain\Evidence;

use App\Domain\Admin\SourceSnapshot;
use App\Domain\SchemaAffiliate\CommercialService;
use App\Models\Product;
use App\Models\ProductSpec;
use App\Models\UseCase;

class PublicProductService
{
    public function __construct(private FoundationPolicy $foundation, private TruthPolicy $truth, private SourceSnapshot $snapshots, private CommercialService $commercial) {}

    public function withRelations(Product $p): array
    {
        $p->loadMissing(['brand', 'categories.category', 'images' => fn ($q) => $q->orderBy('order'), 'relatedFrom' => fn ($q) => $q->whereHas('to', fn ($to) => $to->where('status', 'PUBLISHED'))->with('to.brand')]);
        $data = [...$this->snapshots->scalar($p), 'brand' => $p->brand ? $this->snapshots->scalar($p->brand) : null, 'categories' => $p->categories->map(fn ($r) => [...$this->snapshots->scalar($r), 'category' => $r->category ? $this->snapshots->scalar($r->category) : null])->all(), 'images' => $p->images->map(fn ($r) => $this->snapshots->scalar($r))->all(), 'relatedFrom' => $p->relatedFrom->map(fn ($r) => [...$this->snapshots->scalar($r), 'to' => [...$this->snapshots->scalar($r->to), 'brand' => $r->to->brand ? $this->snapshots->scalar($r->to->brand) : null]])->all()];

        return $this->project($data);
    }

    private function observations(string $id): array
    {
        return ProductSpec::where('productId', $id)->with('source')->get()->all();
    }

    public function project(array $product): array
    {
        $now = (int) now()->valueOf();
        $facts = $this->foundation->resolve($this->observations($product['id']), $now);
        $value = fn ($key) => collect($facts)->first(fn ($f) => $f['key'] === $key && ! $f['conflict'])['value'] ?? null;
        $expiry = $this->truth->timestamp($product['amazonExpiresAt'] ?? null);
        $amazonFresh = ($product['source'] ?? null) === 'AMAZON' && $this->truth->fresh($product['amazonLastSyncAt'] ?? null, 86400000, $now) && (! ($product['amazonExpiresAt'] ?? null) || $expiry !== null && $expiry > $now);
        $priceFact = collect($facts)->first(fn ($f) => $f['key'] === 'price' && ! $f['conflict'] && $f['unit'] === ($product['currency'] ?? null));
        $price = $priceFact['value'] ?? null;
        $rating = $value('rating');
        $reviews = $value('review_count');
        $research = $product['research'] ?? new \stdClass;
        $clean = (array) $research;
        foreach (['discoveryAward' => 'award', 'shortSpecialty' => 'specialty', 'shortVerdict' => 'verdict'] as $key => $specKey) {
            if (app(ManifestPolicy::class)->unsupported((string) ($clean[$key] ?? '')) && ! collect($facts)->contains(fn ($f) => ! $f['conflict'] && $f['key'] === $specKey && array_key_exists($key, $clean) && $f['value'] === $clean[$key])) {
                unset($clean[$key]);
            }
        }
        foreach (['discoveryAward' => 'award', 'shortSpecialty' => 'specialty'] as $key => $specKey) {
            if (! collect($facts)->contains(fn ($f) => ! $f['conflict'] && $f['key'] === $specKey && array_key_exists($key, $clean) && $f['value'] === $clean[$key])) {
                unset($clean[$key]);
            }
        }
        $attributes = array_values(array_filter($facts, fn ($f) => $f['value'] !== null && ! $f['conflict'] && ! preg_match('/^(price|rating|review_count|availability|merchant_status|current_variants)$/D', $f['key'])));
        usort($attributes, fn ($a, $b) => strcmp($a['key'], $b['key']));
        $clean['comparisonAttributes'] = implode("\n", array_map(fn ($f) => $f['key'].': '.(is_string($f['value']) ? $f['value'] : $this->snapshots->json($f['value'])).($f['unit'] ? ' '.$f['unit'] : ''), $attributes));
        $numeric = fn ($v) => is_int($v) || is_float($v);
        $verifiedAt = collect($facts)->first(fn ($f) => $f['key'] === 'price' && ! $f['conflict'])['verifiedAt'] ?? ($amazonFresh ? ($product['amazonLastSyncAt'] ?? null) : null);

        return $this->snapshots->normalize([...$product, 'commercialContext' => $this->commercial->productCommercialContext($product, $facts, $research, $this->commercial->disclosurePolicy()), 'research' => (object) $clean, 'oldPrice' => null, 'priceVerifiedAt' => $verifiedAt, 'price' => $numeric($price) ? $price : ($amazonFresh ? ($product['price'] ?? null) : null), 'rating' => $numeric($rating) ? $rating : ($amazonFresh && ($product['ratingVerified'] ?? false) ? ($product['rating'] ?? null) : null), 'reviewCount' => $numeric($reviews) ? $reviews : ($amazonFresh && ($product['ratingVerified'] ?? false) ? ($product['reviewCount'] ?? null) : null), 'ratingVerified' => $numeric($rating) || $amazonFresh && ($product['ratingVerified'] ?? false)]);
    }

    public function verifiedSnapshot(string $id): array
    {
        $observations = $this->observations($id);
        $facts = $this->foundation->resolve($observations, (int) now()->valueOf());
        usort($facts, fn ($a, $b) => strcmp($a['key'], $b['key']));

        return array_map(fn ($f) => [...$this->snapshots->normalize($f), 'source' => $this->snapshots->scalar(collect($observations)->firstWhere('id', $f['observationId'])->source)], array_values(array_filter($facts, fn ($f) => $f['value'] !== null && ! $f['conflict'])));
    }

    public function liveFit(string $productId, string $useCaseId): ?array
    {
        $use = UseCase::find($useCaseId);

        return $use ? $this->truth->score($this->foundation->resolve($this->observations($productId), (int) now()->valueOf()), $use->requirements, $use->exclusions, $use->methodVersion) : null;
    }
}
