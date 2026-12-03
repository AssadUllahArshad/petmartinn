<?php

namespace App\Domain\Seo;

class ContentPath
{
    public function path(mixed $content): string
    {
        $manifest = data_get($content, 'manifest.slug');
        if ($manifest) {
            return $manifest;
        }
        $type = data_get($content, 'type');
        $slug = data_get($content, 'slug');
        if ($type === 'PAGE') {
            return '/'.$slug;
        }
        if ($type === 'HEALTH') {
            return '/pet-health/'.data_get($content, 'species', 'dogs').'/'.$slug;
        }

        return '/'.(['BEST_GUIDE' => 'best', 'REVIEW' => 'reviews', 'COMPARISON' => 'compare', 'ALTERNATIVES' => 'alternatives', 'HOW_TO' => 'guides', 'ADVICE' => 'advice', 'BUYING_GUIDE' => 'buying-guides', 'DOG_BREED' => 'dog-breeds', 'CAT_BREED' => 'cat-breeds', 'BLOG' => 'blog'][$type] ?? 'blog').'/'.$slug;
    }
}
