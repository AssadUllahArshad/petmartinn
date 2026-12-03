<?php

namespace App\Domain\Evidence;

use App\Casts\JsonNull;
use Carbon\CarbonImmutable;

class TruthPolicy
{
    public const PRIORITY = ['MANUFACTURER' => 1, 'OFFICIAL_MANUAL' => 2, 'TECHNICAL_DOCUMENT' => 2, 'OFFICIAL_DISTRIBUTOR' => 3, 'DISTRIBUTOR' => 3, 'MAJOR_RETAILER' => 4, 'RETAILER' => 4, 'SPECIALIST_PUBLICATION' => 5, 'SPECIALIST' => 5, 'OTHER' => 6];

    public function fresh(mixed $date, int $ttlMilliseconds, ?int $now = null): bool
    {
        $timestamp = $this->timestamp($date);
        $now ??= (int) round(microtime(true) * 1000);

        return $timestamp !== null && $timestamp <= $now && $now - $timestamp <= $ttlMilliseconds;
    }

    public function timestamp(mixed $date): ?int
    {
        if (! $date) {
            return null;
        }try {
            return (int) round((float) (($date instanceof \DateTimeInterface ? $date : new \DateTimeImmutable((string) $date))->format('U.u')) * 1000);
        } catch (\Throwable) {
            return null;
        }
    }

    public function state(mixed $value, ?string $declared = null): string
    {
        if ($declared) {
            return $declared;
        }
        if ($value === null || $value instanceof JsonNull) {
            return 'UNKNOWN';
        }
        if (is_string($value) && preg_match('/^(n\/a|not[ _-]applicable)$/i', trim($value))) {
            return 'NOT_APPLICABLE';
        }
        if (is_string($value) && preg_match('/^(|unknown|not specified|not verified|tbd|pending)$/i', trim($value))) {
            return 'UNKNOWN';
        }

        return $value === false ? 'VERIFIED_FALSE' : 'KNOWN';
    }

    public function volatile(string $key): bool
    {
        return (bool) preg_match('/^(price|availability|rating|review_count|merchant_status|current_variants)$/i', $key);
    }

    public function ttl(string $key): int
    {
        return preg_match('/price|availability/i', $key) ? 86400000 : (preg_match('/rating|review.count|merchant.status/i', $key) ? 7 * 86400000 : 30 * 86400000);
    }

    public function resolve(array $observations, ?int $now = null): array
    {
        $now ??= (int) round(microtime(true) * 1000);
        $keys = array_values(array_unique(array_map(fn ($o) => data_get($o, 'specKey'), $observations)));
        $result = [];
        foreach ($keys as $key) {
            $group = array_values(array_filter($observations, fn ($o) => data_get($o, 'specKey') === $key));
            $current = array_values(array_filter($group, function ($o) use ($key, $now) {
                $value = data_get($o, 'specValue');

                return data_get($o, 'resolution') !== 'REJECTED' && ! in_array(data_get($o, 'valueState'), ['UNKNOWN', 'NOT_APPLICABLE'], true) && ! in_array(data_get($o, 'source.status'), ['BLOCKED', 'STALE'], true) && ! in_array($this->state($value), ['UNKNOWN', 'NOT_APPLICABLE'], true) && data_get($o, 'confidence', 0) > 0 && data_get($o, 'confidence', 0) <= 1 && $this->fresh(data_get($o, 'verifiedAt'), data_get($o, 'isVolatile') || $this->volatile($key) ? $this->ttl($key) : 365 * 86400000, $now) && $this->fresh(data_get($o, 'source.verifiedAt'), 365 * 86400000, $now) && (! data_get($o, 'validUntil') || $this->timestamp(data_get($o, 'validUntil')) > $now);
            }));
            $latest = array_values(array_filter($current, fn ($o) => ! (data_get($o, 'isVolatile') || $this->volatile($key)) || ! collect($current)->contains(fn ($other) => data_get($other, 'source.id') === data_get($o, 'source.id') && $this->timestamp(data_get($other, 'verifiedAt')) > $this->timestamp(data_get($o, 'verifiedAt')))));
            $selected = array_values(array_filter($latest, fn ($o) => data_get($o, 'resolution') === 'SELECTED'));
            $values = array_unique(array_map(fn ($o) => $this->canonical([data_get($o, 'specValue'), data_get($o, 'unit'), data_get($o, 'valueType')]), $latest));
            $conflict = count($selected) > 1 || count($selected) !== 1 && count($values) > 1;
            usort($latest, fn ($a, $b) => (self::PRIORITY[data_get($a, 'source.sourceType')] ?? 99) <=> (self::PRIORITY[data_get($b, 'source.sourceType')] ?? 99) ?: $this->timestamp(data_get($b, 'verifiedAt')) <=> $this->timestamp(data_get($a, 'verifiedAt')) ?: strcmp(data_get($a, 'id'), data_get($b, 'id')));
            $observation = count($selected) === 1 ? $selected[0] : ($conflict && collect($latest)->contains(fn ($o) => data_get($o, 'decisionCritical')) ? null : ($latest[0] ?? null));
            $ids = array_map(fn ($o) => data_get($o, 'id'), $latest);
            sort($ids, SORT_STRING);
            $result[] = ['key' => $key, 'value' => data_get($observation, 'specValue'), 'unit' => data_get($observation, 'unit'), 'conflict' => $conflict, 'observationId' => data_get($observation, 'id'), 'sourceId' => data_get($observation, 'source.id'), 'evidenceIds' => $ids, 'verifiedAt' => data_get($observation, 'verifiedAt')];
        }

        return $result;
    }

    public function score(array $specs, array $requirements, array $exclusions, string $version): array
    {
        $reasons = [];
        $evidence = [];
        $rejected = false;
        $missing = false;
        $unknown = false;
        $known = 0;
        $passed = 0;
        foreach ([['exclusion', $exclusions], ['requirement', $requirements]] as [$kind,$rules]) {
            foreach ($rules as $rule) {
                $rule = (array) $rule;
                $spec = collect($specs)->first(fn ($s) => $s['key'] === $rule['key'] && ! $s['conflict'] && $s['value'] !== null);
                $match = null;
                if ($spec && (($rule['unit'] ?? null) === ($spec['unit'] ?? null)) && isset($rule['value'])) {
                    $actual = $spec['value'];
                    $threshold = $rule['value'];
                    $match = match ($rule['op']) {
                        'eq' => $this->canonical($actual) === $this->canonical($threshold),'gte','lte' => is_int($actual) || is_float($actual) ? (is_int($threshold) || is_float($threshold) ? ($rule['op'] === 'gte' ? $actual >= $threshold : $actual <= $threshold) : null) : null,'includes' => is_array($actual) ? collect($actual)->contains(fn ($v) => $this->canonical($v) === $this->canonical($threshold)) : null,default => null
                    };
                }
                $reasons[] = ['key' => $rule['key'], 'result' => $match, 'kind' => $kind];
                if ($spec && $spec['observationId']) {
                    $evidence[] = $spec['observationId'];
                }
                if ($kind === 'exclusion') {
                    if ($match === true) {
                        $rejected = true;
                    }if ($match === null) {
                        $unknown = true;
                        $missing = true;
                    }
                } elseif ($match === null) {
                    $unknown = true;
                    if (($rule['required'] ?? true) !== false) {
                        $missing = true;
                    }
                } else {
                    $weight = $rule['weight'] ?? 1;
                    $known += $weight;
                    if ($match) {
                        $passed += $weight;
                    } elseif (($rule['required'] ?? true) !== false) {
                        $rejected = true;
                    }
                }
            }
        }
        $evidence = array_values(array_unique($evidence));
        sort($evidence, SORT_STRING);
        $insufficient = ! count($requirements) || $missing || ! $known;

        return ['score' => $rejected ? 0 : ($insufficient ? null : round(10000 * $passed / $known) / 100), 'eligibilityStatus' => $rejected ? 'ineligible' : ($insufficient ? 'insufficient_data' : ($unknown ? 'partially_eligible' : 'eligible')), 'reasons' => $reasons, 'evidence' => $evidence, 'methodVersion' => $version];
    }

    public function canonical(mixed $value): string
    {
        if ($value instanceof JsonNull) {
            return 'null';
        }
        if ($value instanceof \DateTimeInterface) {
            return json_encode(CarbonImmutable::instance($value)->utc()->format('Y-m-d\TH:i:s.v\Z'));
        }
        if (is_object($value)) {
            $value = (array) $value;
            ksort($value, SORT_STRING);
            $parts = [];
            foreach ($value as $key => $item) {
                $parts[] = json_encode((string) $key, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).':'.$this->canonical($item);
            }

            return '{'.implode(',', $parts).'}';
        }
        if (is_array($value)) {
            if (! array_is_list($value)) {
                return $this->canonical((object) $value);
            }

            return '['.implode(',', array_map($this->canonical(...), $value)).']';
        }
        if (is_float($value) && $value == 0.0) {
            return '0';
        }
        $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_float($value) ? preg_replace('/\.0e([+-]?)/', 'e$1', $json) : $json;
    }
}
