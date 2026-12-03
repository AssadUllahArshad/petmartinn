<?php

namespace App\Domain\Seo;

class QueryPolicy
{
    public function state(string $path, string $raw, string $kind, ?int $total = null): array
    {
        $result = $this->queryState($path, $raw, ['kind' => $kind, ...($total !== null ? ['total' => $total] : [])]);

        return ['status' => $result['status'], 'redirect_target' => $result['redirect_target'], 'canonical_target' => $result['canonical_target'], 'normalized_query' => $result['normalized_query'], 'page' => $result['page']];
    }

    public function queryState(string $path, string $raw, array $options): array
    {
        $kind = $options['kind'];
        $total = $options['total'] ?? null;
        $reasons = [];
        $entries = [];
        foreach (explode('&', $raw) as $pair) {
            if ($pair === '') {
                continue;
            }[$k,$v] = array_pad(explode('=', $pair, 2), 2, '');
            $entries[urldecode($k)][] = urldecode($v);
        }
        $clean = [];
        $invalid = strlen($raw) > 2048 || array_sum(array_map('count', $entries)) > 20 || ! preg_match('~^/(?!/)~', $path) || str_contains($path, '\\') || preg_match('/%2f|%5c/i', $path);
        $tracking = false;
        foreach ($entries as $key => $values) {
            if (preg_match('/^utm_[a-z0-9_]+$/i', $key) || in_array($key, ['ref', 'gclid', 'fbclid', 'msclkid', '_gl', 'source', 'campaign'], true)) {
                $tracking = true;

                continue;
            }$values = array_values(array_filter(array_map('trim', $values), fn ($v) => $v !== ''));
            if (count(array_unique($values)) > 1) {
                $invalid = true;
                $reasons[] = 'CONFLICTING_DUPLICATE_PARAMETER:'.$key;

                continue;
            }if (! $values) {
                continue;
            }$value = $values[0];
            if ($key === 'page') {
                if (! in_array($kind, ['ARCHIVE', 'SEARCH'], true) || ! preg_match('/^\d+$/D', $value) || (int) $value < 1 || (int) $value > 1000) {
                    $invalid = true;
                    $reasons[] = 'INVALID_PAGE';
                } elseif ((int) $value > 1) {
                    $clean[$key] = (string) (int) $value;
                }
            } elseif ($key === 'q') {
                if ($kind !== 'SEARCH') {
                    $invalid = true;
                    $reasons[] = 'QUERY_NOT_IMPLEMENTED_ON_ROUTE';
                } else {
                    $clean[$key] = mb_substr($value, 0, 200);
                }
            } elseif ($key === 'species') {
                if ($kind !== 'ARCHIVE' || ! in_array($value, ['dogs', 'cats'], true)) {
                    $invalid = true;
                    $reasons[] = 'INVALID_SPECIES';
                } else {
                    $clean[$key] = $value;
                }
            } elseif ($key === 'category') {
                if ($kind !== 'ARCHIVE' || ! preg_match('~^/(dogs|cats)/[a-z0-9-]+$~D', $value)) {
                    $invalid = true;
                    $reasons[] = 'INVALID_CATEGORY';
                } else {
                    $clean[$key] = $value;
                }
            } elseif ($key === 'sort') {
                if (! in_array($value, ['price-low-high', 'price-high-low', 'newest', 'rating', 'popularity'], true)) {
                    $invalid = true;
                    $reasons[] = 'INVALID_SORT';
                } else {
                    $clean[$key] = $value;
                }
            } elseif (in_array($key, ['brand', 'size', 'feature', 'price', 'min', 'max', 'minPrice', 'maxPrice', 'lifeStage', 'useCase', 'filter'], true)) {
                $clean[$key] = $value;
                $invalid = true;
                $reasons[] = 'UNSUPPORTED_PUBLIC_FILTER:'.$key;
            } else {
                $invalid = true;
                $reasons[] = 'UNSUPPORTED_QUERY_KEY:'.$key;
            }
        }
        ksort($clean);
        $page = (int) ($clean['page'] ?? 1);
        if ($total !== null && $page > 1 && ($page - 1) * ($options['pageSize'] ?? 12) >= $total) {
            $invalid = true;
            $reasons[] = 'EMPTY_OUT_OF_RANGE_PAGE';
        }
        $normalized = $this->encode($clean);
        $preferred = $path.($normalized !== '' ? '?'.$normalized : '');
        $redirect = ! $invalid && ! $tracking && $raw !== $normalized ? $preferred : null;
        $sortless = $clean;
        unset($sortless['sort']);
        $canonical = $invalid || $kind === 'SEARCH' ? null : (isset($clean['sort']) ? $path.($sortless ? '?'.$this->encode($sortless) : '') : $preferred);

        $filtered = isset($clean['q']) || isset($clean['species']) || isset($clean['category']);
        $sorted = isset($clean['sort']);
        $classification = $invalid ? 'INVALID_STATE' : ($kind === 'SEARCH' && $total === 0 ? 'EMPTY_STATE' : ($sorted ? 'SORT_STATE' : ($filtered ? 'USER_FILTER_ONLY' : ($tracking || $raw !== $normalized ? 'DUPLICATE_STATE' : null))));
        if ($raw !== '' && $normalized === '' && ! $tracking && ! $invalid) {
            $classification = 'DUPLICATE_STATE';
        }

        return ['status' => $invalid ? 404 : ($redirect ? 301 : 200), 'redirect_target' => $redirect, 'canonical_target' => $canonical, 'facet_classification' => $classification, 'normalized_query' => $normalized, 'tracking_preserved' => $tracking, 'index_allowed' => ! $invalid && ! $redirect && ! $tracking && ! $sorted && ! $filtered && (! isset($clean['page']) || ($options['paginationIndexApproved'] ?? false) === true), 'robots' => 'noindex,follow', 'crawl_policy' => 'ALLOW', 'sitemap' => false, 'reasons' => $invalid ? $reasons : ['Query states require explicit page-level index approval; no facet landing is activated'], 'page' => $page];
    }

    private function encode(array $values): string
    {
        return str_replace('~', '%7E', str_replace('%2A', '*', http_build_query($values, '', '&', PHP_QUERY_RFC1738)));
    }
}
