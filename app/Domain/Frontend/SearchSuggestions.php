<?php

namespace App\Domain\Frontend;

class SearchSuggestions
{
    public function reference(): array
    {
        static $reference;

        return $reference ??= json_decode(file_get_contents(database_path('schema/search-discovery-reference.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function matchingTopics(string $q, array $categories): array
    {
        $unique = [];
        foreach ($categories as $category) {
            $unique[$category['path']] = $category;
        }
        foreach ($this->reference()['topicLinks'] as $links) {
            foreach ($links as [$name, $path]) {
                $unique[$path] = ['id' => $path, 'name' => $name, 'path' => $path];
            }
        }

        return array_values(array_filter($unique, fn ($row) => str_contains(mb_strtolower($row['name']), mb_strtolower($q))));
    }

    public function term(?string $value): string
    {
        $value = preg_replace('/^[\x{0009}-\x{000d}\x{0020}\x{00a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}\x{feff}]+|[\x{0009}-\x{000d}\x{0020}\x{00a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}\x{feff}]+$/u', '', $value ?? '');
        $units = substr(mb_convert_encoding($value, 'UTF-16LE', 'UTF-8'), 0, 200);

        return mb_convert_encoding($units, 'UTF-8', 'UTF-16LE');
    }

    public function fromQuery(string $raw): array
    {
        $value = null;
        foreach (explode('&', $raw) as $pair) {
            [$key, $text] = array_pad(explode('=', $pair, 2), 2, '');
            if (urldecode($key) === 'q') {
                $value = mb_convert_encoding(urldecode($text), 'UTF-8', 'UTF-8');
                break;
            }
        }
        $q = mb_strtolower($this->term($value), 'UTF-8');
        if (strlen(mb_convert_encoding($q, 'UTF-16LE', 'UTF-8')) < 4) {
            return [];
        }
        $frame = app(PublishedCatalog::class)->load();
        $present = app(Presentation::class);
        $contains = fn ($text) => str_contains(mb_strtolower($text, 'UTF-8'), $q);
        $rows = $frame['pages']->filter(fn ($c) => ! in_array($present->scope($c), ['TRUST_DRAFT', 'RESEARCH_METHOD'], true) && $contains($c->title.' '.$c->excerpt.' '.$c->products->map(fn ($r) => $r->product->title.' '.($r->product->brand?->name ?? 'undefined'))->join(' ')))->take(6)->map(fn ($c) => ['title' => $c->title, 'href' => $frame['routePaths'][$c->id], 'type' => $c->type])->all();
        foreach ($frame['brands']->filter(fn ($b) => $contains($b->name))->take(2) as $brand) {
            $rows[] = ['title' => $brand->name, 'href' => '/brands/'.$brand->slug, 'type' => 'Brand'];
        }
        foreach ($frame['products']->filter(fn ($p) => $contains($p->title.' '.($p->brand?->name ?? 'undefined')))->take(4) as $product) {
            $rows[] = ['title' => $product->title, 'href' => $present->target($product, $frame), 'type' => 'Product'];
        }
        $unique = [];
        foreach ($rows as $row) {
            if ($row['href'] && in_array(explode('#', $row['href'], 2)[0], $frame['paths'], true)) {
                $unique[$row['href']] = $row;
            }
        }

        return array_slice(array_values($unique), 0, 10);
    }
}
