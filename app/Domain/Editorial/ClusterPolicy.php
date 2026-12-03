<?php

namespace App\Domain\Editorial;

use App\Domain\Seo\ContentPath;

class ClusterPolicy
{
    public const TARGETS = ['supporting', 'reviews', 'comparisons', 'howTo', 'products'];

    public function progress(array $cluster): array
    {
        $articles = $cluster['articles'];
        $pillarId = $cluster['pillarId'];
        $pillar = collect($articles)->firstWhere('id', $pillarId);
        $supporting = array_values(array_filter($articles, fn ($a) => $a['id'] !== $pillarId));
        $counts = [
            'supporting' => count(array_filter($supporting, fn ($a) => in_array($a['type'], ['BEST_GUIDE', 'BUYING_GUIDE', 'ADVICE', 'BLOG', 'ALTERNATIVES'], true))),
            'reviews' => count(array_filter($articles, fn ($a) => $a['type'] === 'REVIEW')),
            'comparisons' => count(array_filter($articles, fn ($a) => $a['type'] === 'COMPARISON')),
            'howTo' => count(array_filter($articles, fn ($a) => $a['type'] === 'HOW_TO')),
            'products' => count($cluster['products']),
        ];
        $linked = count(array_filter($supporting, function ($article) use ($pillar, $pillarId) {
            foreach ($article['relatedFrom'] ?? [] as $relation) {
                if (data_get($relation, 'toId') === $pillarId) {
                    return true;
                }
            }
            foreach ($article['blocks'] ?? [] as $block) {
                if (data_get($block, 'type') === 'link' && $pillar && data_get($block, 'url') === app(ContentPath::class)->path($pillar)) {
                    return true;
                }
            }

            return false;
        }));
        $targets = (array) $cluster['targets'];
        $required = 1 + (count($supporting) ? 1 : 0);
        $complete = (int) (bool) $pillar + (int) (count($supporting) > 0 && $linked === count($supporting));
        foreach (self::TARGETS as $key) {
            $target = $targets[$key] ?? 0;
            $required += $target;
            $complete += min($counts[$key], $target);
        }

        return ['counts' => $counts, 'linked' => $linked, 'totalLinks' => count($supporting), 'percent' => (int) round(100 * $complete / $required), 'published' => count(array_filter($articles, fn ($a) => $a['status'] === 'PUBLISHED')), 'pillar' => (bool) $pillar];
    }

    public function suggestions(array $current, array $articles, ?string $pillarId = null): array
    {
        $suggestions = [];
        foreach ($articles as $article) {
            if ($article['id'] === ($current['id'] ?? null) || $article['status'] !== 'PUBLISHED') {
                continue;
            }
            $reason = $article['id'] === $pillarId ? 'Cluster pillar' : (! empty($current['clusterId']) && ($article['clusterId'] ?? null) === $current['clusterId'] ? 'Same topic cluster' : (($article['species'] ?? null) === ($current['species'] ?? null) && array_intersect($article['categoryIds'] ?? [], $current['categoryIds'] ?? []) ? 'Shared topic category' : null));
            if ($reason) {
                $suggestions[] = ['article' => $article, 'reason' => $reason];
            }
        }
        usort($suggestions, fn ($a, $b) => (int) ($b['reason'] === 'Cluster pillar') <=> (int) ($a['reason'] === 'Cluster pillar'));

        return array_slice($suggestions, 0, 15);
    }
}
