<?php

namespace App\Domain\ExternalDistribution;

use App\Domain\Editorial\SourceContract;
use App\Domain\IntentValidation\OverlapPolicy;

class Contracts
{
    public function reference(): array
    {
        static $ref;

        return $ref ??= json_decode(file_get_contents(database_path('schema/external-distribution-reference.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function parse(string $name, mixed $value): array
    {
        $schema = $this->reference()['schemas'][$name] ?? throw new \InvalidArgumentException('Unknown distribution contract');
        $value = json_decode(json_encode($value, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        $value = $this->normalize($value, $schema);
        app(SourceContract::class)->parse($value, $schema);
        $result = $this->arrays($value);
        if ($name === 'experimentSchema') {
            $this->experiment($result);
        }

        return $result;
    }

    private function arrays(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            return count((array) $value) ? array_map($this->arrays(...), (array) $value) : $value;
        }

        return is_array($value) ? array_map($this->arrays(...), $value) : $value;
    }

    private function normalize(mixed $value, array $schema): mixed
    {
        if (isset($schema['anyOf'])) {
            foreach ($schema['anyOf'] as $candidate) {
                if (($candidate['type'] ?? null) === 'null' && $value === null) {
                    return null;
                }
            }
            foreach ($schema['anyOf'] as $candidate) {
                if (($candidate['type'] ?? null) !== 'null') {
                    return $this->normalize($value, $candidate);
                }
            }
        }
        if (is_string($value) && ($schema['x-trim'] ?? false)) {
            $value = preg_replace('/^\s+|\s+$/u', '', $value);
        }
        if (is_string($value) && ($schema['format'] ?? null) === 'uri') {
            $parts = parse_url(trim($value));
            $valid = $parts !== false && isset($parts['scheme']) && preg_match('/^[a-z][a-z0-9+.-]*$/iD', $parts['scheme']);
            if ($valid && in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
                $valid = app(OverlapPolicy::class)->comparableUrl($value) !== null;
            }
            if (! $valid) {
                throw new \InvalidArgumentException('Invalid distribution URL');
            }
        }
        if ($value instanceof \stdClass && ($schema['type'] ?? null) === 'object') {
            $out = new \stdClass;
            foreach ((array) $value as $key => $item) {
                if (isset($schema['properties'][$key])) {
                    $out->{$key} = $this->normalize($item, $schema['properties'][$key]);
                } elseif (($schema['x-object-mode'] ?? 'strict') !== 'strip') {
                    $out->{$key} = is_array($schema['additionalProperties'] ?? null) ? $this->normalize($item, $schema['additionalProperties']) : $item;
                }
            }

            return $out;
        }
        if (is_array($value) && ($schema['type'] ?? null) === 'array') {
            return array_map(fn ($item) => $this->normalize($item, $schema['items'] ?? []), $value);
        }

        return $value;
    }

    private function experiment(array $v): void
    {
        if ($v['conversion_data_if_available'] !== null && (! $v['reliable_conversion_attribution'] || ! $v['conversion_reporting_source'])) {
            throw new \InvalidArgumentException('Conversions require authorized attributable reporting evidence');
        }
        foreach (['conversion_data_if_available', 'referral_sessions', 'Petsmartinn_clicks', 'affiliate_clicks_from_referrals', 'cost', 'index_observed', 'search_visibility_observed'] as $key) {
            if ($v[$key] !== null && ! $v['observed_at']) {
                throw new \InvalidArgumentException('Measured observations require a date');
            }
        }
    }
}
