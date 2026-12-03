<?php

namespace App\Domain\Frontend;

use App\Domain\Editorial\ContentBlocks;
use Illuminate\Support\Collection;

class Presentation
{
    public function localImage(string $url): ?string
    {
        if (! preg_match('~^/(uploads|images)/~', $url) || preg_match('/[\\x00-\\x20\\x7f\\\\?#]/', $url)) {
            return null;
        }
        $path = realpath(public_path(ltrim($url, '/')));
        if (! $path || ! is_file($path)) {
            return null;
        }
        foreach (['uploads', 'images'] as $directory) {
            $root = realpath(public_path($directory));
            if ($root && str_starts_with($path, $root.DIRECTORY_SEPARATOR)) {
                return $path;
            }
        }

        return null;
    }

    public function excerpt(?string $text, int $words = 26): string
    {
        $parts = preg_split('/\s+/u', $text ?? '');

        return implode(' ', array_slice($parts, 0, $words)).(count($parts) > $words ? '…' : '');
    }

    public function label(string $path): string
    {
        $slug = basename($path);

        return ucwords(['car-safety' => 'Travel & Safety', 'dental-care' => 'Dental Products', 'trees-scratchers' => 'Trees & Scratchers', 'litter-boxes' => 'Litter Boxes', 'paw-protection' => 'Paw Protection'][$slug] ?? $slug);
    }

    public function scope(mixed $page): string
    {
        return data_get($page, 'production.fullContent.scope') ?: (data_get($page, 'type') === 'PAGE' ? 'TRUST_DRAFT' : 'ARTICLE');
    }

    public function category(mixed $product): string
    {
        return data_get($product, 'research.featuredCategory') ?: ($product->categories->firstWhere('primary', true)?->category?->path ?? '');
    }

    public function target(mixed $product, array $frame): string
    {
        $id = data_get($product->research, 'fullContent.articleId');

        return data_get($product->research, 'fullContent.sourceState') === 'SOURCE_COMPLETE_READY_FOR_EDITOR' && isset($frame['routePaths'][$id]) ? $frame['routePaths'][$id] : $this->category($product).'#crag-research';
    }

    public function image(array $frame, ?string $url, string $role = 'HERO'): ?array
    {
        $media = $frame['media']->firstWhere('url', $url);
        $proof = $media?->provenance;
        if (! $media || ! in_array($role, ['HERO', 'ARTICLE_BODY', 'CATEGORY_VISUAL', 'PRODUCT_IMAGE', 'EDITORIAL_CONTEXT'], true) || ! is_string(data_get($proof, 'sha256')) || ! preg_match('/^[a-f0-9]{64}$/D', data_get($proof, 'sha256'))) {
            return null;
        }
        if (data_get($proof, 'state') !== 'GENERATED_EDITORIAL' || data_get($proof, 'generator') !== 'imagegen-built-in' || ! is_string(data_get($proof, 'prompt')) || mb_strlen(data_get($proof, 'prompt')) <= 20 || data_get($proof, 'kind') !== 'EDITORIAL_CONTEXT' || $role === 'PRODUCT_IMAGE') {
            return null;
        }

        return ['url' => $media->url, 'alt' => $media->alt, 'caption' => preg_match('/AI-generated editorial context/i', $media->caption) ? $media->caption : 'AI-generated editorial context; not exact product photography. '.$media->caption];
    }

    public function hero(array $frame, mixed $page): ?array
    {
        return $this->image($frame, $page->image, data_get($page->production, 'articleImageRole') ?: 'HERO');
    }

    public function photo(mixed $p): ?string
    {
        return app(MediaPolicy::class)->releaseProductPhoto($p);
    }

    public function topics(array $frame): Collection
    {
        return $frame['pages']->filter(fn ($c) => $this->scope($c) === 'CATEGORY')->map(fn ($c) => ['id' => $c->id, 'path' => $frame['routePaths'][$c->id], 'title' => $c->title, 'species' => $c->species])->concat($frame['surfaces']->filter(fn ($s) => $s['kind'] === 'CATEGORY' && preg_match('~^/(dogs|cats)/~', $s['path']))->map(fn ($s) => ['id' => 'surface:'.$s['path'], 'path' => $s['path'], 'title' => $s['title'], 'species' => explode('/', $s['path'])[1]]))->values();
    }

    public function inCategory(mixed $c, string $category): bool
    {
        return $category === '' || $c->products->contains(fn ($r) => data_get($r->product->research, 'featuredCategory') === $category) || collect($c->blocks)->contains(fn ($b) => data_get($b, 'type') === 'link' && data_get($b, 'url') === $category);
    }

    public function blocks(mixed $page, array $frame): array
    {
        $blocks = json_decode(json_encode(is_array($page->blocks) ? $page->blocks : []));
        $quick = data_get($page->specialized, 'quickVerdict') ?: data_get($page->specialized, 'quickAnswer');
        $first = true;
        $operational = false;
        $out = [];
        $fields = ['Pros' => 'pros', 'Cons' => 'cons', 'Final decision' => 'finalVerdict', 'Final decision framework' => 'overallRecommendation', 'Final verdict' => 'finalVerdict', 'Best for / Who should investigate' => 'whoShouldBuy', 'Not ideal for / Who should skip it' => 'whoShouldSkip'];
        foreach ($blocks as $i => $block) {
            if (data_get($block, 'type') === 'callout' && $first) {
                if (is_string($quick) && trim($quick) !== '') {
                    $block->text = $quick;
                }$first = false;
            }
            if (data_get($block, 'type') === 'h2' && isset($blocks[$i + 1])) {
                $value = data_get($page->specialized, $fields[$block->text ?? ''] ?? '__absent');
                if (is_string($value) && trim($value) !== '') {
                    $blocks[$i + 1] = in_array($block->text, ['Pros', 'Cons'], true) ? (object) ['type' => 'list', 'items' => array_values(array_filter(explode("\n", $value), fn ($v) => $v !== ''))] : (object) ['type' => 'paragraph', 'text' => $value];
                }
            }
            if (in_array(data_get($block, 'type'), ['h2', 'h3'], true)) {
                $operational = (bool) preg_match('/^Affiliate (?:CTA state|status|link status)$/i', trim(data_get($block, 'text', '')));
            }
            if ($operational || preg_match('/AFFILIATE LINK NEEDED|CTA inactive|the owner has not supplied a purchasing destination/i', data_get($block, 'text', ''))) {
                continue;
            }
            if ($block->type === 'image' && ! $this->image($frame, data_get($block, 'url'), 'ARTICLE_BODY')) {
                continue;
            }
            if ($block->type === 'link' && (! $this->allowed(data_get($block, 'url', ''), $frame) || $this->paid($block))) {
                continue;
            }$out[] = $block;
        }

        return $out;
    }

    public function allowed(string $url, array $frame): bool
    {
        if (preg_match('~^/(?!/)~', $url)) {
            return in_array(explode('?', explode('#', $url, 2)[0], 2)[0], $frame['paths'], true);
        }

        return app(ContentBlocks::class)->safeUrl($url) || str_starts_with($url, '#');
    }

    public function paid(mixed $b): bool
    {
        $url = data_get($b, 'url', '');
        $host = parse_url($url, PHP_URL_HOST) ?: '';
        parse_str(parse_url($url, PHP_URL_QUERY) ?: '', $query);

        return preg_match('~^/go(?:/|\?)~', $url) || $host === 'amzn.to' || preg_match('/(^|\.)amazon\.[a-z.]+$/', $host) && array_key_exists('tag', $query) || in_array(data_get($b, 'linkRelationship'), ['AFFILIATE', 'SPONSORED'], true) || in_array('sponsored', preg_split('/\s+/', data_get($b, 'rel', '')), true);
    }

    public function home(array $frame): array
    {
        $used = [];
        $featured = function ($species) use ($frame, &$used) {
            $eligible = $frame['products']->filter(fn ($p) => str_starts_with(data_get($p->research, 'featuredCategory', ''), '/'.$species.'/') && isset($frame['routePaths'][data_get($p->research, 'fullContent.articleId')]));
            $selected = collect();
            $categories = [];
            foreach ($eligible as $p) {
                $category = data_get($p->research, 'featuredCategory');
                if (! isset($categories[$category]) && $selected->count() < 6) {
                    $categories[$category] = true;
                    $selected->push($p);
                }
            }foreach ($eligible as $p) {
                if ($selected->count() < 6 && ! $selected->contains('id', $p->id)) {
                    $selected->push($p);
                }
            }foreach ($selected as $p) {
                $used[data_get($p->research, 'fullContent.articleId')] = true;
            }

            return $selected;
        };
        $dogs = $featured('dogs');
        $cats = $featured('cats');
        $take = function ($types, $species = null, $count = 3) use ($frame, &$used) {
            $rows = $frame['pages']->filter(fn ($c) => in_array($c->type, $types, true) && (! $species || $c->species === $species) && ! isset($used[$c->id]))->sort(fn ($a, $b) => $b->updatedAt <=> $a->updatedAt ?: strcmp($a->id, $b->id))->take($count)->values();
            foreach ($rows as $c) {
                $used[$c->id] = true;
            }

            return $rows;
        };

        return ['dogs' => $dogs, 'cats' => $cats, 'reviews' => $take(['REVIEW'], null, 6), 'comparisons' => $take(['COMPARISON']), 'dogGuides' => $take(['HOW_TO', 'BUYING_GUIDE'], 'dogs'), 'catGuides' => $take(['HOW_TO', 'BUYING_GUIDE'], 'cats'), 'journal' => $take(['BLOG'])];
    }
}
