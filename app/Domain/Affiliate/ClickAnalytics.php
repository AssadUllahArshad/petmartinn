<?php

namespace App\Domain\Affiliate;

use App\Models\AffiliateClick;
use App\Models\Content;
use App\Models\Product;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ClickAnalytics
{
    public function report(array $filters): array
    {
        $start = $this->date($filters['from'] ?? null) ?? CarbonImmutable::now('UTC')->subDays(30);
        $to = $this->date($filters['to'] ?? null);
        $end = $to?->addDay() ?? CarbonImmutable::now('UTC');
        $type = in_array($filters['contentType'] ?? null, ['REVIEW', 'BEST_GUIDE', 'COMPARISON', 'BUYING_GUIDE'], true) ? $filters['contentType'] : null;
        $query = AffiliateClick::where('createdAt', '>=', $start)->where('createdAt', '<', $end);
        if ($type) {
            $query->whereHas('content', fn ($q) => $q->where('type', $type));
        }
        $recent = (clone $query)->orderByDesc('createdAt')->orderBy('id')->limit(100)->get();
        $categories = collect();
        foreach ($recent as $click) {
            foreach ($click->categoryNames as $category) {
                $categories[$category] = ($categories[$category] ?? 0) + 1;
            }
        }

        return ['start' => $start, 'to' => $to, 'type' => $type, 'count' => (clone $query)->count(), 'recent' => $recent, 'categories' => $categories->sortDesc(), 'products' => $this->products($query), 'articles' => $this->articles($query, 20), 'placements' => $this->articles($query, 30, true), 'brands' => (clone $query)->select('brandName')->selectRaw('COUNT(*) AS total')->groupBy('brandName')->orderByRaw('COUNT("brandName") DESC')->orderBy('brandName')->limit(10)->get()];
    }

    public function products(?Builder $query = null, int $take = 10): Collection
    {
        $groups = ($query ? clone $query : AffiliateClick::query())->whereNotNull('productId')->select('productId')->selectRaw('COUNT(*) AS total')->groupBy('productId')->orderByDesc('total')->orderBy('productId')->limit($take)->get();
        $titles = Product::whereIn('id', $groups->pluck('productId'))->pluck('title', 'id');

        return $groups->each(fn ($row) => $row->productTitle = $titles[$row->productId] ?? 'Archived product');
    }

    public function articles(?Builder $query = null, int $take = 10, bool $placements = false): Collection
    {
        $columns = $placements ? ['contentId', 'ctaPlacement'] : ['contentId'];
        $groups = ($query ? clone $query : AffiliateClick::query())->whereNotNull('contentId')->select($columns)->selectRaw('COUNT(*) AS total')->groupBy(...$columns)->orderByDesc('total')->orderBy('contentId');
        if ($placements) {
            $groups->orderBy('ctaPlacement');
        }
        $groups = $groups->limit($take)->get();
        $titles = Content::whereIn('id', $groups->pluck('contentId'))->pluck('title', 'id');

        return $groups->each(fn ($row) => $row->contentTitle = $titles[$row->contentId] ?? 'Archived article');
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            return null;
        }
        [$year, $month, $day] = array_map('intval', explode('-', $value));

        return checkdate($month, $day, $year) ? CarbonImmutable::create($year, $month, $day, 0, 0, 0, 'UTC') : null;
    }
}
