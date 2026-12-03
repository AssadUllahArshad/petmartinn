<?php

namespace App\Domain\Release;

use Carbon\CarbonImmutable;

class MetadataPolicy
{
    private function origin(array $entry, ?string $origin): string
    {
        $valid = app(ReleasePolicy::class)->publicOrigin($origin);
        if ($valid) {
            return $valid;
        }
        $url = parse_url($entry['canonical']);

        return strtolower($url['scheme']).'://'.$url['host'].(isset($url['port']) ? ':'.$url['port'] : '');
    }

    private function iso(mixed $date): string
    {
        return CarbonImmutable::parse($date)->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    public function releaseMetadata(array $entry, array $options = []): array
    {
        $canonical = $this->origin($entry, $options['origin'] ?? null).$entry['path'];
        $article = in_array($entry['type'], ['REVIEW', 'COMPARISON', 'BUYING_GUIDE', 'HOW_TO', 'BLOG'], true);
        $author = $options['author'] ?? null;

        return ['title' => ['absolute' => $entry['seo_title']], 'description' => $entry['meta_description'], 'alternates' => ['canonical' => $canonical], 'robots' => ['index' => ($options['index'] ?? false) && ! ($options['preview'] ?? false) && ! ($options['query'] ?? false), 'follow' => ! ($options['preview'] ?? false)], ...($author ? ['authors' => [['name' => $author]]] : []), 'openGraph' => ['title' => $entry['og_title'], 'description' => $entry['og_description'], 'url' => $canonical, 'type' => $article ? 'article' : 'website', 'images' => [], ...($article ? [...(! empty($options['publishedAt']) ? ['publishedTime' => $this->iso($options['publishedAt'])] : []), ...(! empty($options['updatedAt']) ? ['modifiedTime' => $this->iso($options['updatedAt'])] : []), ...($author ? ['authors' => [$author]] : [])] : [])], 'twitter' => ['card' => 'summary', 'title' => $entry['seo_title'], 'description' => $entry['meta_description'], 'images' => []]];
    }

    public function projectedEntry(array $entry, ?array $content = null): array
    {
        if ($content === null) {
            return $entry;
        }
        $seo = (array) ($content['seo'] ?? []);
        $text = trim(preg_replace('/\s+/u', ' ', $content['excerpt']));
        $description = $seo['description'] ?? '';
        if (! $description) {
            $description = mb_strlen($text) <= 160 ? $text : preg_replace('/\s+\S*$/u', '', mb_substr($text, 0, 159)).'…';
        }

        return [...$entry, 'title' => $content['title'], 'h1' => $content['title'], 'seo_title' => (($seo['title'] ?? '') ?: $content['title']), 'meta_description' => $description, 'og_title' => (($seo['ogTitle'] ?? '') ?: (($seo['title'] ?? '') ?: $content['title'])), 'og_description' => (($seo['ogDescription'] ?? '') ?: $description)];
    }
}
