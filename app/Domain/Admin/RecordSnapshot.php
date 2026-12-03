<?php

namespace App\Domain\Admin;

use App\Models\Content;
use App\Models\ContentCluster;
use App\Models\LegacyModel;
use App\Models\Product;

class RecordSnapshot
{
    public function capture(string $resource, LegacyModel $model): array
    {
        $data = $model->attributesToArray();
        $data['expectedUpdatedAt'] = $model->getRawOriginal('updatedAt');
        if ($model instanceof Product) {
            $data['categoryIds'] = $model->categories()->orderByDesc('primary')->pluck('categoryId')->all();
            $data['relatedProductIds'] = $model->relatedFrom()->pluck('toId')->all();
            $data['gallery'] = $model->images()->orderBy('order')->get()->toArray();
        }
        if ($model instanceof Content) {
            $data['productIds'] = $model->products()->orderBy('order')->pluck('productId')->all();
            $data['categoryIds'] = $model->categories()->pluck('categoryId')->all();
            $data['relatedContentIds'] = $model->relatedFrom()->pluck('toId')->all();
            $data['faqs'] = $model->faqs()->orderBy('order')->get()->toArray();
            $data['sources'] = $model->sources()->orderBy('id')->get()->toArray();
        }
        if ($model instanceof ContentCluster) {
            $data['articleIds'] = $model->articles()->pluck('id')->all();
            $data['productIds'] = $model->products()->pluck('productId')->all();
            $data['categoryIds'] = $model->categories()->pluck('categoryId')->all();
        }

        return $data;
    }
}
