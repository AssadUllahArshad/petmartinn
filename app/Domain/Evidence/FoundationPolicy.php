<?php

namespace App\Domain\Evidence;

class FoundationPolicy
{
    public const STATES = ['KNOWN', 'VERIFIED_FALSE', 'UNKNOWN', 'NOT_APPLICABLE'];

    public function __construct(private TruthPolicy $truth) {}

    public function state(mixed $value, ?string $declared = null): string
    {
        if (in_array($declared, self::STATES, true)) {
            return $declared;
        }if (is_array($value) && ! count($value)) {
            return 'UNKNOWN';
        }

        return $this->truth->state($value);
    }

    public function freshness(mixed $at, string $key, mixed $expires = null, ?int $now = null, bool $volatile = false): string
    {
        $now ??= (int) round(microtime(true) * 1000);
        $timestamp = $this->truth->timestamp($at);
        if ($timestamp === null || $timestamp > $now) {
            return 'UNKNOWN';
        }$ttl = $volatile || $this->truth->volatile($key) ? $this->truth->ttl($key) : 365 * 86400000;
        $expiry = $expires ? $this->truth->timestamp($expires) : $timestamp + $ttl;
        if ($expiry === null) {
            return 'UNKNOWN';
        }$end = min($expiry, $timestamp + $ttl);
        if ($now >= $end) {
            return 'STALE';
        }

        return $now - $timestamp >= $ttl * .8 ? 'AGING' : 'CURRENT';
    }

    public function resolve(array $observations, ?int $now = null): array
    {
        $now ??= (int) round(microtime(true) * 1000);
        $usable = array_values(array_filter($observations, fn ($o) => in_array($this->state(data_get($o, 'specValue'), data_get($o, 'valueState')), ['KNOWN', 'VERIFIED_FALSE'], true) && ! in_array(data_get($o, 'source.status'), ['BLOCKED', 'STALE'], true)));
        $facts = [];
        foreach ($this->truth->resolve($usable, $now) as $f) {
            $group = array_values(array_filter($observations, fn ($o) => data_get($o, 'specKey') === $f['key']));
            $selected = collect($group)->first(fn ($o) => data_get($o, 'id') === $f['observationId']);
            $unresolved = collect($group)->contains(fn ($o) => in_array(data_get($o, 'conflictStatus'), ['UNRESOLVED', 'CONFLICT'], true));
            $conflict = $f['conflict'] || $unresolved;
            $chosen = $selected ?? ($group[0] ?? null);
            $facts[] = [...$f, 'value' => $conflict ? null : $f['value'], 'conflict' => $conflict, 'value_state' => $conflict ? 'UNKNOWN' : ($selected ? $this->state($f['value'], data_get($selected, 'valueState')) : 'UNKNOWN'), 'freshness' => $group ? $this->freshness(data_get($chosen, 'verifiedAt'), $f['key'], data_get($chosen, 'validUntil'), $now, (bool) data_get($chosen, 'isVolatile')) : 'UNKNOWN', 'state_reason' => $conflict ? 'Unresolved evidence conflict' : data_get($selected, 'stateReason'), 'epistemic_class' => 'SOURCE_BACKED_FACT'];
        }
        $seen = [];
        foreach ($observations as $o) {
            $key = data_get($o, 'specKey');
            if (isset($seen[$key]) || collect($usable)->contains(fn ($s) => data_get($s, 'specKey') === $key)) {
                continue;
            }$seen[$key] = true;
            $state = $this->state(data_get($o, 'specValue'), data_get($o, 'valueState'));
            $blocked = in_array(data_get($o, 'source.status'), ['BLOCKED', 'STALE'], true);
            $facts[] = ['key' => $key, 'value' => null, 'unit' => data_get($o, 'unit'), 'conflict' => collect($observations)->contains(fn ($s) => data_get($s, 'specKey') === $key && in_array(data_get($s, 'conflictStatus'), ['CONFLICT', 'UNRESOLVED'], true)), 'observationId' => data_get($o, 'id'), 'sourceId' => data_get($o, 'source.id'), 'evidenceIds' => [data_get($o, 'id')], 'verifiedAt' => data_get($o, 'verifiedAt'), 'value_state' => $blocked ? 'UNKNOWN' : $state, 'freshness' => in_array($state, ['UNKNOWN', 'NOT_APPLICABLE'], true) ? 'UNKNOWN' : $this->freshness(data_get($o, 'verifiedAt'), $key, data_get($o, 'validUntil'), $now, (bool) data_get($o, 'isVolatile')), 'state_reason' => data_get($o, 'stateReason'), 'epistemic_class' => 'SOURCE_BACKED_FACT'];
        }

        return $facts;
    }

    public function imageReady(mixed $image): bool
    {
        return data_get($image, 'verification_status') === 'VERIFIED' && data_get($image, 'exact_model_variant') && data_get($image, 'image_source') && data_get($image, 'alt_text') && data_get($image, 'verified_at') && in_array(data_get($image, 'rights_status'), ['OWNER_SUPPLIED', 'OFFICIAL_ALLOWED', 'LICENSED'], true) && count(data_get($image, 'rights_evidence_source_ids', [])) > 0;
    }

    public function readiness(mixed $product, array $observations, ?object $metadata, ?int $now = null): array
    {
        $now ??= (int) round(microtime(true) * 1000);
        $facts = $this->resolve($observations, $now);
        $get = fn ($key) => collect($facts)->first(fn ($f) => $f['key'] === $key && ! $f['conflict'] && in_array($f['value_state'], ['KNOWN', 'VERIFIED_FALSE'], true) && $f['value'] !== null);
        $identity = collect(['exact_product_name', 'brand', 'product_type', 'species'])->every(function ($key) use ($get, $observations) {
            $f = $get($key);

            return $f && is_string($f['value']) && collect($observations)->contains(fn ($o) => data_get($o, 'id') === $f['observationId'] && (TruthPolicy::PRIORITY[data_get($o, 'source.sourceType')] ?? 99) <= 2);
        });
        $source = collect($observations)->contains(fn ($o) => (TruthPolicy::PRIORITY[data_get($o, 'source.sourceType')] ?? 99) <= 2 && $this->truth->fresh(data_get($o, 'source.verifiedAt'), 365 * 86400000, $now) && ! in_array(data_get($o, 'source.status'), ['BLOCKED', 'STALE'], true));
        $reference = json_decode(file_get_contents(database_path('schema/foundation-reference.json')), true);
        $profile = $reference['profiles'][data_get($metadata, 'profile', '') ?? ''] ?? null;
        $spec = $profile && ($get('product_type')['value'] ?? null) === data_get($metadata, 'profile') && collect($profile['required'])->every(fn ($k) => (bool) $get($k));
        $conflict = ! collect($facts)->contains(fn ($f) => $f['conflict']);
        $freshness = count($observations) > 0 && collect($observations)->filter(fn ($o) => data_get($o, 'decisionCritical'))->every(fn ($o) => in_array($this->freshness(data_get($o, 'verifiedAt'), data_get($o, 'specKey'), data_get($o, 'validUntil'), $now, (bool) data_get($o, 'isVolatile')), ['CURRENT', 'AGING'], true));
        $image = collect(data_get($metadata, 'images', []))->contains(fn ($i) => $this->imageReady($i));
        $demo = data_get($product, 'isDemo') === true;
        $excluded = $demo || data_get($product, 'source') === 'AMAZON_MOCK' || in_array(data_get($metadata, 'product_status'), ['DISCONTINUED', 'REPLACED'], true);

        return ['identity_pass' => $identity, 'source_pass' => $source, 'spec_pass' => (bool) $spec, 'conflict_pass' => $conflict, 'freshness_pass' => $freshness, 'image_pass' => $image, 'verification_status' => $excluded && $demo ? 'UNVERIFIED' : (! $conflict ? 'BLOCKED' : ($identity && $source ? 'VERIFIED' : (count($observations) > 0 && collect($observations)->every(fn ($o) => $this->freshness(data_get($o, 'verifiedAt'), data_get($o, 'specKey'), data_get($o, 'validUntil'), $now, (bool) data_get($o, 'isVolatile')) === 'STALE') ? 'STALE' : (count($observations) ? 'PARTIALLY_VERIFIED' : 'UNVERIFIED')))), 'readiness' => $excluded || ! $conflict ? 'PRODUCT_BLOCKED' : ($identity && $source && $spec && $freshness && $image ? 'PRODUCT_READY' : 'PRODUCT_PARTIAL'), 'discovery_eligible' => ! $excluded && data_get($product, 'status') === 'PUBLISHED' && $identity && $source && $conflict && $freshness && $image, 'profile_inputs_complete' => (bool) $spec, 'ranking_input_status' => 'INSUFFICIENT_DATA', 'ranking_input_reason' => 'No use-case-specific requirements, weights, hard disqualifiers and subject context evaluated in Step 2', 'facts' => $facts];
    }
}
