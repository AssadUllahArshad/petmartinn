<?php

namespace App\Domain\Frontend;

use App\Domain\Editorial\CompletionPolicy;

class MediaPolicy
{
    public function isBundledArtwork(?string $url): bool
    {
        return in_array($url, ['/images/hero-dog.svg', '/images/guide-walk.svg', ...array_map(fn ($name) => '/images/product-'.$name.'.svg', ['harness', 'leash', 'hoodie', 'socks', 'bed', 'balm'])], true);
    }

    public function heroPhoto(?string $url): string
    {
        return $url && ! $this->isBundledArtwork($url) ? $url : '/images/retail/walk.webp';
    }

    public function categoryPhoto(mixed $category): string
    {
        $image = data_get($category, 'image');
        if ($image && ! $this->isBundledArtwork($image)) {
            return $image;
        }
        $path = data_get($category, 'path');

        return '/images/retail/'.match (true) {
            $path === '/cats' || str_starts_with($path, '/cats/') => 'cat.webp', preg_match('/clothing|hoodie/', $path) === 1 => 'clothing.webp', preg_match('/paw|sock/', $path) === 1 => 'paws.webp', preg_match('/car|seat-belt/', $path) === 1 => 'car.webp', preg_match('/leash/', $path) === 1 => 'leash.webp', preg_match('/harness/', $path) === 1 => 'walk.webp', default => 'dog.webp'
        };
    }

    public function productPhoto(mixed $product): ?string
    {
        $r = data_get($product, 'research');
        if (! data_get($product, 'isDemo') && data_get($r, 'imagePresentation') === 'NO_IMAGE_CARD') {
            return null;
        }
        $workflow = data_get($r, 'imageWorkflow');
        if (! data_get($product, 'isDemo') && $workflow && ! app(CompletionPolicy::class)->imagePermissionAllowsUse(data_get($workflow, 'rights_status', ''), data_get($workflow, 'permissionEvidence'))) {
            return null;
        }
        $image = data_get($product, 'mainImage');
        if ($image && ! $this->isBundledArtwork($image)) {
            return $image;
        }
        if (! data_get($product, 'isDemo')) {
            return null;
        }
        $names = ['everyday-adventure-harness' => 'harness', 'weekend-rope-leash' => 'leash', 'cozy-club-dog-hoodie' => 'hoodie', 'gentle-grip-dog-socks' => 'socks', 'window-watch-cat-perch' => 'perch', 'road-companion-travel-mat' => 'mat', 'curious-cat-play-wand' => 'wand', 'all-season-paw-balm' => 'balm'];
        $name = $names[data_get($product, 'slug')] ?? null;

        return $name ? '/images/retail/'.$name.'.webp' : null;
    }

    public function contentPhoto(mixed $content): ?string
    {
        $image = data_get($content, 'image');
        if ($image && ! $this->isBundledArtwork($image)) {
            return $image;
        }
        $type = data_get($content, 'type');
        if (! is_string($type)) {
            throw new \InvalidArgumentException('Content type required');
        }
        if (str_ends_with($type, 'BREED') || in_array($type, ['HEALTH', 'PAGE'], true) || ! $this->isBundledArtwork($image)) {
            return null;
        }

        return '/images/retail/'.($type === 'BLOG' ? 'journal.webp' : 'guide.webp');
    }

    public function photoAlt(?string $url, ?string $alt, string $fallback): string
    {
        return $this->isBundledArtwork($url) ? $fallback : ($alt ?: $fallback);
    }

    public function releaseProductPhoto(mixed $product): ?string
    {
        $r = (array) data_get($product, 'research', []);
        $workflow = data_get($r, 'imageWorkflow');
        if (data_get($product, 'isDemo') || ! $workflow || ! in_array(data_get($workflow, 'rights_status'), ['RIGHTS_VERIFIED', 'OWNER_PROVIDED', 'LICENSED'], true) || ! app(CompletionPolicy::class)->imagePermissionAllowsUse(data_get($workflow, 'rights_status'), data_get($workflow, 'permissionEvidence'))) {
            return null;
        }
        unset($r['imagePresentation']);

        return $this->productPhoto(['mainImage' => data_get($product, 'mainImage'), 'slug' => data_get($product, 'slug'), 'isDemo' => data_get($product, 'isDemo'), 'research' => $r]);
    }
}
