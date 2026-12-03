<?php

namespace App\Domain\Editorial;

use App\Domain\Admin\ResourceRegistry;
use App\Models\Content;
use App\Models\ContentCluster;

class ClusterWorkspace
{
    public function editor(string $resource, ?string $id, array $form): array
    {
        $empty = ['progress' => null, 'suggestions' => []];
        if ($resource !== 'clusters' && ! app(ResourceRegistry::class)->contentType($resource)) {
            return $empty;
        }
        $articles = Content::with(['categories', 'relatedFrom'])->orderBy('title')->get()->map(function ($article) {
            $data = $article->attributesToArray();
            $data['categoryIds'] = $article->categories->pluck('categoryId')->all();
            $data['relatedFrom'] = $article->relatedFrom->map->attributesToArray()->all();

            return $data;
        })->all();
        $policy = app(ClusterPolicy::class);
        if ($resource === 'clusters') {
            $cluster = $id ? ContentCluster::with('products')->find($id) : null;

            return ['progress' => $cluster ? $policy->progress(['pillarId' => $cluster->pillarId, 'targets' => $cluster->targets, 'articles' => array_values(array_filter($articles, fn ($a) => ($a['clusterId'] ?? null) === $id)), 'products' => $cluster->products->all()]) : null, 'suggestions' => []];
        }
        $cluster = ! empty($form['clusterId']) ? ContentCluster::find($form['clusterId']) : null;

        return ['progress' => null, 'suggestions' => $policy->suggestions(['id' => $id, 'clusterId' => $form['clusterId'] ?? null, 'species' => $form['species'] ?? null, 'categoryIds' => $form['categoryIds'] ?? []], $articles, $cluster?->pillarId)];
    }
}
