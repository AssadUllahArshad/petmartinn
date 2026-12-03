<?php

namespace App\Domain\Frontend;

use App\Domain\Editorial\CompletionPolicy;

class HomePolicy
{
    public function matchesHomeSection(string $id, mixed $article): bool
    {
        $types = ['dog-food' => 'BUYING_GUIDE', 'health' => 'HEALTH', 'journal' => 'BLOG', 'best' => 'BEST_GUIDE', 'reviews' => 'REVIEW', 'comparisons' => 'COMPARISON', 'guides' => 'BUYING_GUIDE', 'dog-breeds' => 'DOG_BREED', 'cat-breeds' => 'CAT_BREED', 'advice' => 'ADVICE'];

        return (! isset($types[$id]) || data_get($article, 'type') === $types[$id]) && (! str_starts_with($id, 'dog-') || data_get($article, 'species') === 'dogs') && (! str_starts_with($id, 'cat-') || data_get($article, 'species') === 'cats') && (! str_ends_with($id, '-guides') || in_array(data_get($article, 'type'), ['BEST_GUIDE', 'BUYING_GUIDE', 'HOW_TO'], true));
    }

    public function withDiscoverySections(array $sections): array
    {
        $names = app(CompletionPolicy::class)->reference()['homeSectionNames'];
        $missing = [];
        foreach (['dog-products', 'cat-products', 'editor-picks'] as $id) {
            if (! in_array($id, array_column($sections, 'id'), true)) {
                $missing[] = ['id' => $id, 'title' => $names[$id], 'enabled' => true, 'contentIds' => [], 'categoryIds' => []];
            }
        }
        $position = collect($sections)->search(fn ($s) => $s['id'] === 'categories');
        array_splice($sections, $position === false ? 0 : $position + 1, 0, $missing);

        return $sections;
    }

    public function visibleHomeSection(string $id, array $counts): bool
    {
        return match ($id) {
            'method' => true, 'dog-products' => $counts['dogs'] > 0, 'cat-products' => $counts['cats'] > 0, 'editor-picks' => $counts['picks'] > 0, 'categories', 'pets' => $counts['categories'] > 0, 'brands' => $counts['brands'] > 0, default => $counts['articles'] > 0
        };
    }
}
