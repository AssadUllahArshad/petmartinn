<?php

namespace App\Domain\Evidence;

use App\Models\Content;
use App\Models\EvidenceSource;
use App\Models\LegacyModel;
use App\Models\PageManifest;
use App\Models\ProductSpec;
use App\Models\UseCase;

class ManifestFingerprint
{
    public function calculate(string $pageId): string
    {
        $page = PageManifest::findOrFail($pageId);
        $stable = $this->attributes($page);
        foreach (['updatedAt', 'indexable', 'status', 'affiliateStatus'] as $key) {
            unset($stable->{$key});
        }$content = $page->contentId ? Content::find($page->contentId) : null;
        $productIds = [];
        if ($content) {
            $copy = $this->attributes($content);
            $copy->sources = $content->sources()->orderBy('id')->get()->map(fn ($m) => $this->attributes($m))->all();
            $products = $content->products()->orderBy('order')->orderBy('productId')->get();
            $productIds = $products->pluck('productId')->all();
            $copy->products = $products->map(fn ($m) => $this->attributes($m))->all();
            $stable->content = $copy;
        } else {
            $stable->content = null;
        }
        $sources = EvidenceSource::whereIn('id', $page->sourceIds)->orderBy('id')->get()->map(fn ($m) => $this->attributes($m))->all();
        $specs = ProductSpec::whereIn('productId', $productIds)->with('source')->orderBy('id')->get()->map(function ($m) {
            $row = $this->attributes($m);
            $row->source = $this->attributes($m->source);

            return $row;
        })->all();
        $method = $page->useCaseId ? UseCase::find($page->useCaseId) : null;

        return hash('sha256', app(TruthPolicy::class)->canonical((object) ['stable' => $stable, 'sources' => $sources, 'specs' => $specs, 'method' => $method ? $this->attributes($method) : null]));
    }

    private function attributes(LegacyModel $model): \stdClass
    {
        $value = new \stdClass;
        foreach (array_keys($model->getAttributes()) as $key) {
            $value->{$key} = $model->getAttribute($key);
        }

        return $value;
    }
}
