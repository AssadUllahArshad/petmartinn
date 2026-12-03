<?php

namespace App\Domain\Frontend;

class CatalogQuery
{
    private function number(mixed $value): int|float|null
    {
        if (! is_string($value)) {
            return null;
        }
        $text = trim($value);
        if (! preg_match('/^(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?$/iD', $text)) {
            return null;
        }
        $number = (float) $text;

        return is_finite($number) && $number >= 0 && $number <= 9007199254740991 ? $number : null;
    }

    public function queryFrom(array $params): array
    {
        $result = [];
        foreach (['q', 'brand'] as $key) {
            if (is_string($params[$key] ?? null)) {
                $result[$key] = $params[$key];
            }
        }
        foreach (['min', 'max', 'rating'] as $key) {
            $value = $this->number($params[$key] ?? null);
            if ($value !== null && ($key !== 'rating' || $value <= 5)) {
                $result[$key] = $value;
            }
        }
        if (is_string($params['sort'] ?? null) && in_array($params['sort'], ['featured', 'popular', 'price-asc', 'price-desc', 'rating', 'newest'], true)) {
            $result['sort'] = $params['sort'];
        }
        $page = $this->number($params['page'] ?? null);
        $result['page'] = $page !== null && $page <= intdiv(2147483647, 12) + 1 ? max(1, (int) floor($page)) : 1;

        return $result;
    }
}
