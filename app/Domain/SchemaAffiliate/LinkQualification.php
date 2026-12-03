<?php

namespace App\Domain\SchemaAffiliate;

class LinkQualification
{
    public function qualifiedLinkRel(array $block, array $storedAffiliateUrls = []): ?string
    {
        $url = $block['url'] ?? '';
        $recognized = in_array($url, array_filter($storedAffiliateUrls, fn ($v) => $v !== ''), true) || preg_match('~^/go(?:/|\?)~', $url);
        $parts = parse_url($url);
        if ($parts !== false && isset($parts['scheme'], $parts['host'])) {
            $host = strtolower($parts['host']);
            $tag = false;
            foreach (explode('&', $parts['query'] ?? '') as $pair) {
                if (urldecode(explode('=', $pair, 2)[0]) === 'tag') {
                    $tag = true;
                }
            }
            $recognized = $recognized || $host === 'amzn.to' || preg_match('/(^|\.)amazon\.[a-z.]+$/D', $host) && $tag;
        }
        $paid = $recognized || in_array($block['linkRelationship'] ?? '', ['AFFILIATE', 'SPONSORED'], true);
        $valid = ['sponsored', 'nofollow', 'noopener', 'noreferrer', 'ugc'];
        $rel = array_values(array_unique(array_filter(preg_split('/\s+/', $block['rel'] ?? ''), fn ($v) => in_array($v, $valid, true))));
        if ($paid) {
            $rel = array_values(array_unique([...$rel, 'sponsored', 'nofollow', 'noopener']));
        }

        return $rel ? implode(' ', $rel) : null;
    }
}
