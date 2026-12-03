<?php

namespace App\Domain\Amazon;

class Ranking
{
    private function words(string $s): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($s)));
    }

    private function matches(string $s, string $term): bool
    {
        return str_contains(' '.$this->words($s).' ', ' '.$this->words($term).' ');
    }

    private function clamp(float $v): float
    {
        return max(0, min(1, $v));
    }

    public function category(array $item, array $rule): ?array
    {
        $content = $item['title'].' '.implode(' ', array_column($item['nodes'], 'name'));
        if (collect($rule['excludedTerms'])->contains(fn ($t) => $this->matches($content, $t))) {
            return null;
        }$species = str_starts_with($rule['categoryPath'], '/dogs') ? 'dog' : (str_starts_with($rule['categoryPath'], '/cats') ? 'cat' : null);
        if ($species && ! $this->matches($content, $species) && ! $this->matches($content, $species.'s')) {
            return null;
        }
        if ($item['mock']) {
            $path = app(RulePolicy::class)->mockPath($rule);
            if ($path && in_array($path, $item['mockCategoryPaths'] ?? [], true)) {
                return ['tier' => 0, 'label' => 'Exact category', 'basis' => 'Simulated fixture taxonomy; not verified Amazon classification', 'destination' => $rule['categoryId']];
            }
        }
        if (! $item['mock'] && ! empty($rule['browseNodeId']) && in_array($rule['browseNodeId'], array_column($item['nodes'], 'id'), true)) {
            return ['tier' => 0, 'label' => 'Exact category', 'basis' => 'Mapped Amazon browse node', 'destination' => $rule['categoryId']];
        }
        if (! $item['mock'] && collect($rule['exactTerms'])->contains(fn ($t) => $this->matches($content, $t))) {
            return ['tier' => 0, 'label' => 'Exact category', 'basis' => 'Title / browse-node term match (estimated relevance)', 'destination' => $rule['categoryId']];
        }
        foreach ($rule['fallbacks'] as $i => $f) {
            if (! empty($f['browseNodeId']) && in_array($f['browseNodeId'], array_column($item['nodes'], 'id'), true) || collect($f['terms'])->contains(fn ($t) => $this->matches($content, $t))) {
                return ['tier' => $i + 1, 'label' => $f['label'], 'basis' => 'Approved related-category fallback', 'destination' => $f['destinationCategoryId'] ?? $rule['categoryId']];
            }
        }

        return null;
    }

    public function validPerformance(?array $p, ?int $now = null): bool
    {
        $now ??= time();
        if (! $p || empty($p['source']) || empty($p['measuredAt']) || empty($p['windowStart']) || empty($p['windowEnd'])) {
            return false;
        }$measured = strtotime($p['measuredAt']);
        $start = strtotime($p['windowStart']);
        $end = strtotime($p['windowEnd']);

        return $measured !== false && $start !== false && $end !== false && $start < $end && $end <= $measured && $measured <= $now && $now - $measured <= 30 * 86400;
    }

    private function mean(array $values): ?float
    {
        $values = array_values(array_filter($values, fn ($v) => $v !== null));

        return $values ? pow(array_product($values), 1 / count($values)) : null;
    }

    private function metric(?array $p, string $key, float $max = INF): ?float
    {
        $v = $p[$key] ?? null;

        return $v !== null && is_numeric($v) && is_finite((float) $v) && $v >= 0 && $v <= $max ? (float) $v : null;
    }

    public function rank(array $items, array $rule, array $query, array $existing = []): array
    {
        $relevant = [];
        foreach ($items as $item) {
            $match = $this->category($item, $rule);
            if ($match) {
                $relevant[] = ['item' => $item, 'match' => $match];
            }
        }
        $filtered = array_values(array_filter($relevant, function ($r) use ($query) {
            foreach (['minPrice' => ['price', true], 'maxPrice' => ['price', false], 'minRating' => ['rating', true], 'minReviews' => ['reviewCount', true]] as $filter => [$key,$min]) {
                if (isset($query[$filter]) && ($r['item'][$key] === null || ($min ? $r['item'][$key] < $query[$filter] : $r['item'][$key] > $query[$filter]))) {
                    return false;
                }
            }

            return true;
        }));
        $exact = array_values(array_filter($filtered, fn ($r) => $r['match']['tier'] === 0));
        $pool = $query['onlyExact'] ? ($exact ?: ($query['allowFallback'] ? $filtered : [])) : ($query['allowFallback'] ? $filtered : $exact);
        $ranked = [];
        foreach ($pool as $row) {
            $p = $row['item'];
            $match = $row['match'];
            $peers = array_column(array_values(array_filter($pool, fn ($x) => $x['match']['tier'] === $match['tier'] && $x['item']['currency'] === $p['currency'])), 'item');
            $prices = array_values(array_filter(array_column($peers, 'price'), fn ($v) => $v !== null));
            $bestPrice = $prices ? min($prices) : null;
            $commission = $p['price'] !== null && $p['commissionRate'] !== null ? $p['price'] * $p['commissionRate'] : null;
            $commissions = [];
            foreach ($peers as $peer) {
                if ($peer['price'] !== null && $peer['commissionRate'] !== null) {
                    $commissions[] = $peer['price'] * $peer['commissionRate'];
                }
            }$maxCommission = $commissions ? max($commissions) : null;
            $priceScore = $p['price'] !== null && $bestPrice !== null ? ($p['price'] == 0 ? 1 : $this->clamp($bestPrice / $p['price'])) : null;
            $rating = $p['rating'] !== null ? $this->clamp($p['rating'] / 5) : null;
            $review = $p['reviewCount'] !== null ? $this->clamp(log1p($p['reviewCount']) / log1p(10000)) : null;
            $category = $match['tier'] === 0 ? 1 : max(.2, .8 - ($match['tier'] - 1) * .15);
            $keywords = array_values(array_unique(array_filter(explode(' ', $this->words($query['keywords'] ?: $rule['categoryName'])), fn ($v) => $v !== '')));
            $text = $p['title'].' '.implode(' ', $p['features']).' '.implode(' ', array_column($p['nodes'], 'name'));
            $keyword = $keywords ? count(array_filter($keywords, fn ($w) => $this->matches($text, $w))) / count($keywords) : 0;
            $ranks = array_values(array_filter($p['nodes'], fn ($n) => $n['salesRank'] !== null && (! empty($rule['browseNodeId']) ? $n['id'] === $rule['browseNodeId'] : collect($rule['exactTerms'])->contains(fn ($t) => $this->matches($n['name'], $t)))));
            $popularity = $ranks ? $this->clamp(1 - log10(min(array_column($ranks, 'salesRank'))) / 5) : null;
            $saved = $existing[$p['asin']] ?? null;
            $performance = $saved['performance'] ?? null;
            $observed = $this->validPerformance($performance) ? $this->metric($performance, 'observedConversionRate', 1) : null;
            $measured = [];
            foreach ($peers as $peer) {
                $metric = $existing[$peer['asin']]['performance'] ?? null;
                if ($this->validPerformance($metric) && ($metric['windowStart'] ?? null) === ($performance['windowStart'] ?? null) && ($metric['windowEnd'] ?? null) === ($performance['windowEnd'] ?? null)) {
                    $measured[] = $metric;
                }
            }$rates = array_values(array_filter(array_map(fn ($m) => $this->metric($m, 'observedConversionRate', 1), $measured), fn ($v) => $v !== null));
            $maxRate = max([0, ...$rates]);
            $conversion = $observed !== null ? ($maxRate == 0 ? 0 : $observed / $maxRate) : (count(array_filter([$popularity, $rating, $review, $priceScore], fn ($v) => $v !== null)) ? $this->mean([$popularity, $rating, $review, $priceScore, $category, $keyword]) : null);
            $epc = $this->validPerformance($performance) ? $this->metric($performance, 'earningsPerClick') : null;
            $earnings = array_values(array_filter(array_map(fn ($m) => $this->metric($m, 'earningsPerClick'), $measured), fn ($v) => $v !== null));
            $maxEpc = max([0, ...$earnings]);
            $economic = $epc !== null ? ($maxEpc == 0 ? 0 : $epc / $maxEpc) : ($commission !== null && $maxCommission !== null ? ($maxCommission == 0 ? 0 : $this->clamp($commission / $maxCommission)) : null);
            $basis = $observed !== null ? 'Observed conversion rate, normalized against measured peers in the same category/currency/reporting window; not a predicted conversion rate' : 'Geometric proxy index from available popularity, rating, reviews, relative price, category and keywords; not a conversion rate';
            $parts = [['label' => 'Conversion Potential', 'weight' => 35, 'score' => $conversion, 'basis' => $basis], ['label' => 'Estimated Commission Per Sale', 'weight' => 25, 'score' => $economic, 'basis' => $epc !== null ? 'Authorized observed earnings per click replaces commission proxy; normalized in the same reporting window' : ($p['commissionSource'] ?: 'Commission rate not provided')], ['label' => 'Category Relevance', 'weight' => 15, 'score' => $category, 'basis' => $match['basis']], ['label' => 'Rating Score', 'weight' => 10, 'score' => $rating, 'basis' => $p['rating'] !== null ? 'Returned rating / 5' : 'Not provided'], ['label' => 'Review Strength', 'weight' => 10, 'score' => $review, 'basis' => $p['reviewCount'] !== null ? 'Log-scaled returned review count; saturation at 10,000' : 'Not provided'], ['label' => 'Price Competitiveness', 'weight' => 5, 'score' => $priceScore, 'basis' => $priceScore !== null ? 'Lowest comparable price / product price, same category tier and currency' : 'Not provided']];
            foreach ($parts as &$part) {
                $part['contribution'] = ($part['score'] ?? 0) * $part['weight'];
                $part['score'] = $part['score'] !== null ? $part['score'] * 100 : null;
            }unset($part);
            $score = round(array_sum(array_column($parts, 'contribution')) * 100) / 100;
            $result = [...$p, 'categoryTier' => $match['tier'], 'categoryMatch' => $match['label'], 'categoryBasis' => $match['basis'], 'destinationCategoryId' => $match['destination'], 'keywordMatch' => $keyword * 100, 'estimatedCommissionPerSale' => $commission, 'conversionPotential' => $conversion !== null ? $conversion * 100 : null, 'conversionBasis' => $basis, 'commissionWeightedPotential' => $commission !== null && $conversion !== null ? $commission * ($observed ?? $conversion) : null, 'opportunityScore' => $score, 'breakdown' => $parts, 'signalCoverage' => array_sum(array_column(array_filter($parts, fn ($part) => $part['score'] !== null), 'weight')), 'alreadyImported' => $saved !== null, 'importedProductId' => $saved['id'] ?? null, 'performance' => $performance];
            if (! isset($query['minOpportunity']) || $score >= $query['minOpportunity']) {
                $ranked[] = $result;
            }
        }
        if (! $ranked && $query['onlyExact'] && $query['allowFallback'] && $exact) {
            return $this->rank(array_column(array_values(array_filter($relevant, fn ($r) => $r['match']['tier'] > 0)), 'item'), $rule, $query, $existing);
        }
        $key = match ($query['sort']) {
            'commission' => 'estimatedCommissionPerSale','rate' => 'commissionRate','rating' => 'rating','reviews' => 'reviewCount','price' => 'price',default => 'opportunityScore'
        };
        usort($ranked, fn ($a, $b) => $a['categoryTier'] <=> $b['categoryTier'] ?: (($b[$key] ?? -1) <=> ($a[$key] ?? -1)) ?: strcmp($a['asin'], $b['asin']));

        return array_slice($ranked, 0, $query['maxResults']);
    }
}
