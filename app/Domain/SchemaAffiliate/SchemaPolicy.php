<?php

namespace App\Domain\SchemaAffiliate;

use App\Domain\Affiliate\AffiliatePolicy;
use App\Domain\Evidence\TruthPolicy;
use Illuminate\Validation\ValidationException;

class SchemaPolicy
{
    public const VERSION = 'schema-affiliate-1.0.0';

    public const MISSING_DISCLOSURE = ['text' => '', 'status' => 'DISCLOSURE_MISSING', 'owner_approval_required' => true, 'approval_id' => null, 'owner_id' => null, 'approved_at' => null, 'scope' => 'NONE'];

    private const FIELDS = ['Product' => ['name', 'brand', 'model', 'image', 'description', 'sku', 'mpn', 'url'], 'Review' => ['itemReviewed', 'author', 'reviewBody', 'name', 'url', 'datePublished', 'dateModified'], 'FAQPage' => ['mainEntity'], 'Article' => ['headline', 'description', 'author', 'datePublished', 'dateModified', 'url'], 'WebPage' => ['name', 'description', 'url', 'datePublished', 'dateModified'], 'BreadcrumbList' => ['itemListElement'], 'AggregateRating' => [], 'Offer' => []];

    private const REQUIRED = ['Product' => ['name'], 'Review' => ['itemReviewed', 'author', 'reviewBody'], 'FAQPage' => ['mainEntity'], 'Article' => ['headline'], 'WebPage' => ['name'], 'BreadcrumbList' => ['itemListElement'], 'AggregateRating' => [], 'Offer' => []];

    private function forbidden(string $field): bool
    {
        return preg_match('/^(?:aggregateRating|offers?|price|lowPrice|highPrice|priceCurrency|availability|reviewCount|ratingCount|ratingValue|bestRating|worstRating|seller)$/iD', $field) === 1;
    }

    private function typeNames(mixed $value): array
    {
        return array_map(function ($v) {
            $parts = preg_split('~[/#]~', (string) ($v ?? ''));

            return end($parts);
        }, is_array($value) ? $value : [$value]);
    }

    private function equal(mixed $a, mixed $b): bool
    {
        return json_encode($a, JSON_THROW_ON_ERROR) === json_encode($b, JSON_THROW_ON_ERROR);
    }

    public function forbiddenSchemaClaim(mixed $value): bool
    {
        if (is_object($value)) {
            $value = (array) $value;
        }
        if (! is_array($value)) {
            return false;
        }
        foreach ($value as $key => $child) {
            if ($this->forbidden((string) $key) || $key === '@type' && count(array_intersect($this->typeNames($child), ['Offer', 'AggregateRating', 'Rating'])) || $this->forbiddenSchemaClaim($child)) {
                return true;
            }
        }

        return false;
    }

    public function schemaEligibility(array $input): array
    {
        $asOf = app(TruthPolicy::class)->timestamp($input['as_of']);
        if ($asOf === null) {
            throw new \InvalidArgumentException('Valid explicit audit time required');
        }
        $type = $input['schema_type'];
        if (! isset(self::FIELDS[$type])) {
            throw new \InvalidArgumentException('Unknown schema type');
        }
        $deny = in_array($type, ['Offer', 'AggregateRating'], true);
        $checks = $passed = [];
        foreach ($input['fields'] as $v) {
            $why = [];
            $value = $v['value'] ?? null;
            if ($value === null || is_string($value) && trim($value) === '' || is_array($value) && count($value) === 0) {
                $why[] = 'EMPTY_VALUE';
            }
            if (! in_array($v['field'], self::FIELDS[$type], true)) {
                $why[] = 'FIELD_NOT_ALLOWED';
            }
            if ($this->forbidden($v['field']) || $this->forbiddenSchemaClaim($value)) {
                $why[] = 'FORBIDDEN_CLAIM';
            }
            if ($v['entity_id'] !== $input['entity_id']) {
                $why[] = 'ENTITY_MISMATCH';
            }
            if ($v['conflict']) {
                $why[] = 'SOURCE_CONFLICT';
            }
            if (! $v['visible'] && ! ($v['metadata'] && in_array($v['field'], ['url', 'datePublished', 'dateModified'], true))) {
                $why[] = 'NOT_VISIBLE';
            }
            if ($v['visible'] && (! array_key_exists('visible_value', $v) || ! $this->equal($value, $v['visible_value']))) {
                $why[] = 'VISIBLE_VALUE_MISMATCH';
            }
            if (! count($v['source_ids']) || ! array_key_exists('verified_value', $v) || ! $this->equal($value, $v['verified_value'])) {
                $why[] = 'SOURCE_SUPPORT_MISSING';
            }
            if ($v['field'] === 'image' && (! ($v['rights_permitted'] ?? false) || ! $v['visible'])) {
                $why[] = 'IMAGE_RIGHTS_OR_RENDER_MISSING';
            }
            if ($v['field'] === 'itemListElement' && ! ($v['route_verified'] ?? false)) {
                $why[] = 'ROUTE_PROOF_MISSING';
            }
            if (preg_match('/datePublished|dateModified/', $v['field'])) {
                $date = app(TruthPolicy::class)->timestamp($value);
                if ($date === null || $date > $asOf) {
                    $why[] = 'INVALID_OR_FUTURE_DATE';
                }
            }
            $checks[] = ['field' => $v['field'], 'result' => $why ? 'FAIL' : 'PASS', 'reason' => $why, 'source_ids' => $v['source_ids']];
            if (! $why) {
                $passed[] = $v;
            }
        }
        $missing = array_values(array_diff(self::REQUIRED[$type], array_column($passed, 'field')));
        foreach ($missing as $field) {
            if (! in_array($field, array_column($checks, 'field'), true)) {
                $checks[] = ['field' => $field, 'result' => 'FAIL', 'reason' => ['REQUIRED_FIELD_MISSING'], 'source_ids' => []];
            }
        }
        $pageAllowed = $input['public'] && $input['approved'] && ! $input['blocked'] && ! $input['is_demo'];
        $extra = match ($type) {
            'Review' => ($input['review_author_valid'] ?? null) === true && ($input['review_substantive'] ?? null) === true && ($input['review_scope_clear'] ?? null) === true, 'FAQPage' => ($input['faq_source_supported'] ?? null) === true, 'BreadcrumbList' => ($input['breadcrumb_hierarchy_stable'] ?? null) === true, default => true
        };
        $eligible = $pageAllowed && ! $deny && ! $missing && $extra;
        $failed = array_values(array_filter($checks, fn ($c) => $c['result'] === 'FAIL'));
        $reason = [...(! $pageAllowed ? ['PAGE_STATE_BLOCKED'] : []), ...($deny ? ['OFFER_AND_AGGREGATE_NOT_AUTHORIZED'] : []), ...array_map(fn ($k) => 'REQUIRED_FIELD_MISSING:'.$k, $missing), ...(! $extra ? ['TYPE_SPECIFIC_SUPPORT_MISSING'] : []), ...array_map(fn ($c) => $c['field'].':'.implode(',', $c['reason']), $failed)];
        $supported = fn ($token) => count($input['fields']) > 0 && ! $missing && collect($checks)->every(fn ($c) => ! collect($c['reason'])->contains(fn ($r) => str_contains($r, $token)));
        $value = null;
        if ($eligible) {
            $value = ['@context' => 'https://schema.org', '@type' => $type];
            foreach ($passed as $field) {
                $value[$field['field']] = $field['value'];
            }
        }

        return ['page_id' => $input['page_id'], 'schema_type' => $type, 'schema_version' => self::VERSION, 'eligibility' => ! $eligible ? 'BLOCKED' : ($failed ? 'PARTIAL' : 'ELIGIBLE'), 'visible_content_support' => $supported('VISIBLE'), 'source_support' => $supported('SOURCE'), 'entity_match' => count($input['fields']) > 0 && collect($input['fields'])->every(fn ($v) => $v['entity_id'] === $input['entity_id']), 'required_fields_present' => ! $deny && ! $missing, 'forbidden_claims_absent' => ! $deny && ! collect($checks)->contains(fn ($c) => in_array('FORBIDDEN_CLAIM', $c['reason'], true)), 'page_state_allowed' => $pageAllowed, 'schema_eligible' => $eligible, 'fields_included' => $eligible ? array_column($passed, 'field') : [], 'fields_blocked' => ! $eligible ? array_values(array_unique([...array_column($input['fields'], 'field'), ...$missing])) : array_column($failed, 'field'), 'field_checks' => $checks, 'reason' => $reason, 'source_ids' => array_values(array_unique(collect($input['fields'])->flatMap(fn ($v) => $v['source_ids'])->all())), 'generated_at' => $input['as_of'], 'value' => $value];
    }

    public function approvedDisclosure(array $d): bool
    {
        return $d['status'] === 'DISCLOSURE_APPROVED' && ! $d['owner_approval_required'] && trim($d['text']) !== '' && ($d['approval_id'] ?? '') !== '' && $d['approval_id'] !== null && ($d['owner_id'] ?? '') !== '' && $d['owner_id'] !== null && ($d['approved_at'] ?? '') !== '' && $d['approved_at'] !== null && $d['scope'] === 'GLOBAL_AND_CTA';
    }

    public function factualCta(string $text, string $merchant): string
    {
        return trim($text) === '' || preg_match('/buy now|buy for|lowest|best deal|limited|in stock|out of stock|[$€£]|\d+(?:\.\d+)?\s*(?:USD|EUR|GBP)|click here/i', $text) ? (strtolower($merchant) === 'amazon' ? 'Check Current Price on Amazon' : 'View at Merchant') : $text;
    }

    public function ctaEligibility(array $f): array
    {
        $c = $f['context'] ?? null;
        $safe = false;
        try {
            if ($f['destination']) {
                app(AffiliatePolicy::class)->destination($f['destination']);
                $safe = true;
            }
        } catch (\InvalidArgumentException|ValidationException) {
        }
        $gates = ['entity_verified' => ($c['entity_verified'] ?? false) && $f['product_id'] === $f['expected_product_id'] && $c['product_id'] === $f['product_id'], 'relationship_valid' => ($c['relationship_valid'] ?? null) === true, 'claim_provenance_pass' => ($c['claim_provenance_pass'] ?? null) === true, 'affiliate_destination_pass' => $safe && in_array($f['destination'] ?? '', $c['active_destinations'] ?? [], true), 'disclosure_pass' => $c !== null && $this->approvedDisclosure($c['disclosure']), 'paid_link_pass' => in_array('sponsored', preg_split('/\s+/', $f['rel']), true), 'public_state_pass' => ($c['public_allowed'] ?? null) === true && $c['is_demo'] === false];
        $allowed = collect($gates)->every(fn ($v) => $v === true);

        return ['status' => $allowed ? 'CTA_READY' : 'CTA_BLOCKED', 'commercial_module' => $allowed ? 'COMMERCIAL_MODULE_READY' : 'COMMERCIAL_MODULE_BLOCKED', 'gates' => $gates, 'reason' => array_keys(array_filter($gates, fn ($v) => ! $v)), 'destination' => $allowed ? $f['destination'] : null, 'text' => $this->factualCta($f['text'] ?? '', $f['merchant'] ?? ''), 'affiliate_state' => ! $f['destination'] ? 'AFFILIATE LINK NEEDED' : ($allowed ? 'READY' : 'REVIEW_REQUIRED')];
    }

    public function publicationSafety(array $f): bool
    {
        return $f['content_pass'] && $f['claim_pass'] && (! $f['monetized'] || $f['disclosure_pass'] && $f['affiliate_link_safety_pass']) && $f['schema_safe'] && (! $f['image_required'] || $f['image_safe']) && $f['editorial_approval'];
    }

    public function monetizationReadiness(array $attempts, bool $monetized): string
    {
        return ! $monetized ? 'NOT_MONETIZED' : ($attempts && collect($attempts)->every(fn ($c) => $c['status'] === 'CTA_READY') ? 'MONETIZATION_READY' : (collect($attempts)->contains(fn ($c) => $c['status'] === 'CTA_READY') ? 'MONETIZATION_PARTIAL' : 'MONETIZATION_BLOCKED'));
    }

    public function legacySchemaSafe(mixed $value): bool
    {
        if ($this->forbiddenSchemaClaim($value)) {
            return false;
        }
        if (is_object($value)) {
            $value = (array) $value;
        }
        if (is_array($value)) {
            if (count(array_intersect($this->typeNames($value['@type'] ?? null), ['Product', 'Review', 'FAQPage', 'Offer', 'AggregateRating']))) {
                return false;
            }

            return collect($value)->every(fn ($v) => $this->legacySchemaSafe($v));
        }

        return true;
    }

    public function classifyOutbound(string $url, string $purpose = 'EDITORIAL_REFERENCE', array $storedDestinations = []): string
    {
        $rel = app(LinkQualification::class)->qualifiedLinkRel(['url' => $url], $storedDestinations);

        return $rel && in_array('sponsored', preg_split('/\s+/', $rel), true) ? 'AFFILIATE_PAID' : (preg_match('~^/(?!/)|^#~', $url) ? 'INTERNAL' : $purpose);
    }
}
