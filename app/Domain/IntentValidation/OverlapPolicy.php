<?php

namespace App\Domain\IntentValidation;

use App\Domain\SearchGrammar\GrammarEngine;
use GuzzleHttp\Psr7\UriResolver;
use League\Uri\Uri;

class OverlapPolicy
{
    public const METHOD = 'petsmartinn-intent-overlap-v1';

    public const WEIGHTS = ['intent' => 25, 'entity' => 20, 'recommendation' => 20, 'unique_data' => 10, 'serp' => 25];

    /** Comparison-only normalization. Never use this value as a saved merchant destination. */
    public function comparableUrl(string $raw): ?string
    {
        try {
            $raw = trim(preg_replace('/[\x09\x0a\x0d]/', '', $raw), "\x00..\x20");
            if (! preg_match('/^https?:/i', $raw)) {
                return null;
            }
            $parts = preg_split('/(?=[?#])/', $raw, 2);
            $parts[0] = str_replace('\\', '/', $parts[0]);
            $parts[0] = preg_replace('~^(https?):/*~i', '$1://', $parts[0]);
            $uri = Uri::new(implode('', $parts));
            if (! $uri->getHost() || ! in_array($uri->getScheme(), ['http', 'https'], true)) {
                return null;
            }
            $host = $this->ipv4Host($uri->getHost());
            $uri = $uri->withHost($host)->withFragment(null);
            $path = $uri->getPath() ?: '/';
            $segments = explode('/', $path);
            foreach ($segments as &$segment) {
                if (preg_match('/^(?:\.|%2e){1,2}$/iD', $segment)) {
                    $segment = str_repeat('.', preg_match_all('/\.|%2e/i', $segment));
                }
            }unset($segment);
            $uri = $uri->withPath(UriResolver::removeDotSegments(implode('/', $segments)));
            $pairs = [];
            foreach (explode('&', $uri->getQuery() ?? '') as $index => $part) {
                if ($part === '') {
                    continue;
                }$pair = explode('=', $part, 2);
                $key = $this->decoded($pair[0]);
                $value = $this->decoded($pair[1] ?? '');
                if (preg_match('/^utm_|^(msockid|gclid|fbclid)$/i', $key)) {
                    continue;
                }$pairs[] = ['key' => $key, 'value' => $value, 'index' => $index];
            }
            usort($pairs, fn ($a, $b) => strcmp(mb_convert_encoding($a['key'], 'UTF-16BE', 'UTF-8'), mb_convert_encoding($b['key'], 'UTF-16BE', 'UTF-8')) ?: $a['index'] <=> $b['index']);
            $query = implode('&', array_map(fn ($p) => $this->encoded($p['key']).'='.$this->encoded($p['value']), $pairs));
            $uri = $uri->withQuery($query === '' ? null : $query);

            return preg_replace('~/$~', '', (string) $uri);
        } catch (\Throwable) {
            return null;
        }
    }

    private function decoded(string $value): string
    {
        $value = urldecode($value);
        $previous = mb_substitute_character();
        mb_substitute_character(0xFFFD);
        try {
            return mb_scrub($value, 'UTF-8');
        } finally {
            mb_substitute_character($previous);
        }
    }

    private function encoded(string $value): string
    {
        return str_replace('%2A', '*', urlencode($value));
    }

    private function ipv4Host(string $host): string
    {
        if (str_starts_with($host, '[')) {
            $bytes = @inet_pton(substr($host, 1, -1));
            if ($bytes === false || strlen($bytes) !== 16) {
                throw new \InvalidArgumentException('Invalid IPv6 host');
            }
            $groups = array_values(unpack('n8', $bytes));
            $start = -1;
            $length = 0;
            for ($i = 0; $i < 8; $i++) {
                if ($groups[$i] !== 0) {
                    continue;
                }$j = $i;
                while ($j < 8 && $groups[$j] === 0) {
                    $j++;
                }if ($j - $i > $length) {
                    $start = $i;
                    $length = $j - $i;
                }$i = $j - 1;
            }
            $hex = array_map(dechex(...), $groups);
            if ($length < 2) {
                return '['.implode(':', $hex).']';
            }

            return '['.implode(':', array_slice($hex, 0, $start)).'::'.implode(':', array_slice($hex, $start + $length)).']';
        }
        $parts = explode('.', rtrim($host, '.'));
        $last = end($parts);
        if (! preg_match('/^(?:\d+|0x[0-9a-f]*)$/iD', $last)) {
            return $host;
        }
        if (count($parts) > 4) {
            throw new \InvalidArgumentException('Invalid IPv4 host');
        }
        $numbers = [];
        foreach ($parts as $part) {
            $base = 10;
            if (str_starts_with(strtolower($part), '0x')) {
                $base = 16;
                $part = substr($part, 2);
            } elseif (strlen($part) > 1 && $part[0] === '0') {
                $base = 8;
                $part = substr($part, 1);
            }if ($part === '') {
                $numbers[] = 0;

                continue;
            }$pattern = match ($base) {
                16 => '/^[0-9a-f]{1,8}$/iD',8 => '/^[0-7]{1,11}$/D',default => '/^\d{1,10}$/D'
            };
            if (! preg_match($pattern, $part)) {
                throw new \InvalidArgumentException('Invalid IPv4 host');
            }$numbers[] = (int) base_convert($part, $base, 10);
        }
        foreach (array_slice($numbers, 0, -1) as $number) {
            if ($number > 255) {
                throw new \InvalidArgumentException('Invalid IPv4 host');
            }
        }
        $last = array_pop($numbers);
        $limit = 256 ** (4 - count($numbers));
        if ($last >= $limit) {
            throw new \InvalidArgumentException('Invalid IPv4 host');
        }$address = $last;
        foreach ($numbers as $i => $number) {
            $address += $number * (256 ** (3 - $i));
        }

        return implode('.', array_map(fn ($shift) => (string) (($address >> $shift) & 255), [24, 16, 8, 0]));
    }

    /** Round a bounded nonnegative similarity like ECMAScript Number.toFixed(2). */
    private function round2(float $value): float
    {
        if ($value < .005) {
            return 0;
        }$bits = unpack('Q', pack('d', $value))[1];
        $exponent = (($bits >> 52) & 0x7FF) - 1023;
        $mantissa = ($bits & ((1 << 52) - 1)) | (1 << 52);
        $numerator = $mantissa * 100;
        $denominator = 1 << (52 - $exponent);
        $whole = intdiv($numerator, $denominator);
        if ($numerator % $denominator >= intdiv($denominator, 2)) {
            $whole++;
        }

        return $whole / 100;
    }

    public function setOverlap(array $a, array $b, ?callable $normalize = null): array
    {
        $normalize ??= fn ($s) => $s;
        $prepare = fn ($values) => array_values(array_unique(array_filter(array_map($normalize, $values), fn ($v) => $v !== '' && $v !== null), SORT_STRING));
        $a = $prepare($a);
        $b = $prepare($b);
        $shared = array_values(array_intersect($a, $b));
        $union = array_values(array_unique([...$a, ...$b], SORT_STRING));
        $order = fn ($a, $b) => strcmp(mb_convert_encoding($a, 'UTF-16BE', 'UTF-8'), mb_convert_encoding($b, 'UTF-16BE', 'UTF-8'));
        usort($shared, $order);
        usort($union, $order);

        return ['shared' => $shared, 'union' => $union, 'shared_count' => count($shared), 'union_count' => count($union), 'score' => $a && $b ? $this->round2(100 * count($shared) / count($union)) : null];
    }

    public function urlOverlap(array $a, array $b): array
    {
        return $this->setOverlap($a, $b, fn ($s) => $this->comparableUrl($s) ?? '');
    }

    public function overlapSignal(?float $score): string
    {
        return $score === null ? 'INSUFFICIENT_EVIDENCE' : ($score >= 70 ? 'STRONG_MERGE_SIGNAL' : ($score >= 40 ? 'MANUAL_REVIEW' : 'SEPARATION_MORE_LIKELY'));
    }

    public function similarity(array $dimensions): array
    {
        foreach (self::WEIGHTS as $key => $weight) {
            if (! array_key_exists($key, $dimensions)) {
                throw new \InvalidArgumentException('Explicit unknown dimensions required');
            }
        }
        foreach ($dimensions as $value) {
            if ($value !== null && (! (is_int($value) || is_float($value)) || ! is_finite((float) $value) || $value < 0 || $value > 100)) {
                throw new \InvalidArgumentException('Dimension score outside 0–100');
            }
        }
        $weight = 0;
        $sum = 0;
        $unknown = [];
        foreach (self::WEIGHTS as $key => $w) {
            if ($dimensions[$key] === null) {
                $unknown[] = $key;
            } else {
                $weight += $w;
                $sum += $dimensions[$key] * $w;
            }
        }$partial = $weight ? $this->round2($sum / $weight) : null;

        return ['method_version' => self::METHOD, 'dimension_weights' => self::WEIGHTS, 'dimensions' => $dimensions, 'overall_similarity' => count($unknown) === 0 ? $partial : null, 'known_dimensions_similarity' => $partial, 'known_weight' => $weight, 'unknown_dimensions' => $unknown];
    }

    public function relationship(array $i): array
    {
        if ($i['prohibited']) {
            return ['decision' => 'DO_NOT_CREATE', 'reason' => 'Existing commercial safety/medical/breed policy blocks expansion; no review manufactured', 'confidence' => 'MEDIUM'];
        }
        if ($i['utility']) {
            return ['decision' => 'NOINDEX_UTILITY', 'reason' => 'Supporting/filter state has no independent useful search answer', 'confidence' => 'MEDIUM'];
        }
        if (! $i['both_live'] || $i['observed_urls'] === null) {
            return ['decision' => 'HOLD', 'reason' => 'Sibling live evidence missing; no inferred overlap', 'confidence' => 'LOW'];
        }
        if ($i['same_job'] && $i['same_answer_signature'] && $i['observed_urls'] >= 40) {
            return ['decision' => $i['explicit_state_variants'] ? 'CANONICAL' : 'MERGE', 'reason' => 'Same structured job/answer with corroborating observed-source overlap; manual editorial heuristic, not a Google rule or rank claim', 'confidence' => 'MEDIUM'];
        }
        if ($i['distinct_job'] && $i['distinct_modules'] && $i['verified_independent_inputs'] && $i['observed_urls'] < 40) {
            return ['decision' => 'SEPARATE', 'reason' => 'Different observed jobs, required modules and existing independent inputs; final data/publication gates remain separate', 'confidence' => 'MEDIUM'];
        }

        return ['decision' => 'HOLD', 'reason' => 'No sufficient joint basis for separation or consolidation; raw URL similarity alone is insufficient', 'confidence' => 'LOW'];
    }

    public function confidence(bool $localeConfirmed, ?bool $stable, int $sampleCount, bool $clear): string
    {
        if ($localeConfirmed && $stable === true && $sampleCount >= 2 && $clear) {
            return 'HIGH';
        }

        return $clear && $sampleCount >= 1 && $stable !== false ? 'MEDIUM' : 'LOW';
    }

    public function answerSignature(string $query): string
    {
        $query = app(GrammarEngine::class)->normalize($query);
        $query = preg_replace(['/\b(?:leads?|leashes)\b/', '/\b(?:non slip|anti slip|grip)\b/'], ['leash', 'antislip'], $query);
        $words = array_filter(explode(' ', $query), fn ($w) => $w !== '' && ! in_array($w, ['a', 'an', 'the', 'for', 'of', 'and', 'with', 'best', 'to'], true));
        $map = ['dogs' => 'dog', 'cats' => 'cat', 'toys' => 'toy', 'foods' => 'food', 'harnesses' => 'harness', 'socks' => 'sock', 'boots' => 'boot', 'treats' => 'treat', 'beds' => 'bed', 'puppies' => 'puppy', 'leashes' => 'leash', 'collars' => 'collar', 'reviews' => 'review', 'carriers' => 'carrier', 'bowls' => 'bowl', 'crates' => 'crate', 'chews' => 'chew'];
        $words = array_values(array_unique(array_map(fn ($w) => $map[$w] ?? $w, $words)));
        sort($words, SORT_STRING);

        return implode(' ', $words);
    }

    public function existingAssetOwns(array $asset, array $target): bool
    {
        if ($asset['type'] !== $target['type'] || ! count($target['product_ids']) || array_diff($target['product_ids'], $asset['product_ids'])) {
            return false;
        }$words = fn ($s) => trim(preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($s, 'UTF-8')));

        return count($target['model_names']) > 0 && collect($target['model_names'])->every(fn ($model) => trim($model) !== '' && str_contains($words($asset['title']), $words($model)));
    }

    public function walkingHarnessEvidenceApplicable(string $query, bool $explicitHarnessContext): bool
    {
        return $explicitHarnessContext && ! preg_match('/\b(?:car|vehicle|crash|restraint)\b/i', $query);
    }
}
