<?php

namespace App\Domain\Editorial;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ContentBlocks
{
    public const TYPES = ['paragraph', 'h2', 'h3', 'list', 'quote', 'callout', 'table', 'image', 'link', 'product', 'comparison'];

    public function validate(array $blocks, array $original = []): void
    {
        if (! array_is_list($blocks) || count($blocks) > 5000) {
            throw ValidationException::withMessages(['blocks' => 'Use an ordered list of at most 5000 content blocks.']);
        }
        foreach ($blocks as $index => $block) {
            $value = (array) $block;
            if (! is_string($value['type'] ?? null)) {
                throw ValidationException::withMessages(["blocks.$index.type" => 'A block type is required.']);
            }
            if (! in_array($value['type'], self::TYPES, true)) {
                $unchanged = collect($original)->contains(fn ($old) => json_encode($old) === json_encode($block));
                if (! $unchanged) {
                    throw ValidationException::withMessages(["blocks.$index" => 'This unsupported block can be preserved unchanged; it cannot be silently converted.']);
                }

                continue;
            }
            Validator::make($value, ['text' => 'sometimes|string|max:100000', 'items' => 'sometimes|array', 'items.*' => 'string', 'rows' => 'sometimes|array', 'rows.*' => 'array', 'rows.*.*' => 'string', 'productId' => 'sometimes|string', 'productIds' => 'sometimes|array', 'productIds.*' => 'string', 'pros' => 'sometimes|array', 'cons' => 'sometimes|array', 'cta' => 'sometimes|string|max:100', 'trackingLabel' => 'sometimes|string|max:100', 'linkRelationship' => 'sometimes|in:EDITORIAL,AFFILIATE,SPONSORED', 'rel' => ['sometimes', 'string', 'max:120', 'regex:/^(?:(?:sponsored|nofollow|noopener|noreferrer|ugc)(?:\s+|$))*$/']])->validate();
            foreach (['url', 'affiliateUrl'] as $key) {
                if (isset($value[$key]) && $value[$key] !== '' && ! $this->safeUrl($value[$key], $key === 'url')) {
                    throw ValidationException::withMessages(["blocks.$index.$key" => 'Enter a safe HTTP(S) URL or internal path.']);
                }
            }
        }
    }

    public function productIds(array $blocks): array
    {
        $ids = [];
        foreach ($blocks as $block) {
            $block = (array) $block;
            if (($block['type'] ?? '') === 'product' && ! empty($block['productId'])) {
                $ids[] = $block['productId'];
            }
            if (($block['type'] ?? '') === 'comparison') {
                $ids = [...$ids, ...($block['productIds'] ?? [])];
            }
        }

        return array_values(array_unique($ids));
    }

    public function safeUrl(mixed $url, bool $internal = false): bool
    {
        if (! is_string($url) || strlen($url) > 4096 || $url !== trim($url) || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return false;
        }
        if ($internal && preg_match('~^/(?!/)~', $url)) {
            return true;
        }
        $parts = parse_url($url);

        return $parts !== false && in_array(strtolower($parts['scheme'] ?? ''), ['https', 'http'], true) && ! empty($parts['host']) && ! isset($parts['user']) && ! isset($parts['pass']);
    }
}
