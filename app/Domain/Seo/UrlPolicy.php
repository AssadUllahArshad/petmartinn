<?php

namespace App\Domain\Seo;

use App\Domain\Editorial\SourceContract;
use App\Domain\Evidence\TruthPolicy;

class UrlPolicy
{
    public function reference(): array
    {
        static $ref;

        return $ref ??= json_decode(file_get_contents(database_path('schema/url-governance-reference.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function queryState(string $path, string $raw, array $options): array
    {
        return app(QueryPolicy::class)->queryState($path, $raw, $options);
    }

    public function optionalNumber(?string $value): int|float|null
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        if (! preg_match('/^\d+(?:\.\d+)?$/D', trim($value))) {
            return null;
        }
        $number = (float) $value;

        return is_finite($number) && $number <= 10000000 ? $number : null;
    }

    public function indexEligibility(array $f): array
    {
        $gates = ['intent_pass' => $f['intent_pass'], 'data_pass' => $f['data_pass'], 'value_pass' => $f['value_pass'], 'duplication_pass' => $f['duplication_pass'], 'canonical_pass' => $f['preferred_canonical'], 'public_status_pass' => $f['public'] && $f['status'] === 200 && ! $f['is_demo'], 'index_intent_pass' => $f['index_intent_approved'], 'template_pass' => $f['template_pass'], 'schema_not_required' => true, 'crawl_pass' => $f['crawl_pass'], 'editorial_approval_pass' => $f['editorial_approval_pass'], 'image_pass' => $f['page_type'] !== 'PRODUCT_REVIEW' || $f['image_ready'], 'medical_review_pass' => ! $f['medical_review_required'] || $f['medical_review_pass']];

        return ['INDEX_ELIGIBLE' => collect($gates)->every(fn ($v) => $v === true), 'MONETIZATION_READY' => $f['affiliate_active'], 'gates' => $gates, 'hold_reasons' => array_keys(array_filter($gates, fn ($v) => $v !== true))];
    }

    public function facetEligibility(array $f): array
    {
        $all = collect($f['gates'])->every(fn ($v) => $v === true) && $f['approval_record_id'] !== null && $f['approval_record_id'] !== '' && $f['approved_path'] !== null && $f['approved_path'] !== '';
        $type = ! $f['supported'] ? 'INVALID_STATE' : ($f['empty'] ? 'EMPTY_STATE' : ($f['sort'] ? 'SORT_STATE' : ($f['duplicate'] ? 'DUPLICATE_STATE' : ($all ? 'SEO_LANDING' : 'USER_FILTER_ONLY'))));

        return ['classification' => $type, 'INDEX_ELIGIBLE' => $type === 'SEO_LANDING', 'automatic_route_created' => false, 'sitemap_included' => false];
    }

    public function sitemapEligibility(array $f): bool
    {
        return $f['public'] && $f['status'] === 200 && $f['index_eligible'] && ! $f['noindex'] && $f['canonical_self'] && ! $f['redirect'] && ! $f['private'] && ! $f['is_demo'] && $f['state_type'] === 'PREFERRED_PAGE';
    }

    public function sitemapSegment(string $type): string
    {
        return ['PRODUCT_REVIEW' => 'reviews', 'COMPARISON' => 'comparisons', 'BEST_FOR' => 'best-for', 'GUIDE' => 'guides', 'CATEGORY_HUB' => 'categories', 'PRODUCT' => 'products'][$type] ?? 'editorial';
    }

    public function meaningfulLastmod(array $dates, string $asOf): ?string
    {
        $now = app(TruthPolicy::class)->timestamp($asOf);
        $valid = array_values(array_filter($dates, function ($date) use ($now) {
            $at = app(TruthPolicy::class)->timestamp($date);

            return $date && $at !== null && $now !== null && $at <= $now;
        }));
        usort($valid, fn ($a, $b) => app(TruthPolicy::class)->timestamp($a) <=> app(TruthPolicy::class)->timestamp($b));

        return $valid ? end($valid) : null;
    }

    public function controlledState(array $f): array
    {
        $parts = parse_url($f['url']);
        if ($parts === false) {
            throw new \InvalidArgumentException('Invalid URL state');
        }
        $path = $parts['path'] ?? '/';
        $raw = $parts['query'] ?? '';
        $query = $this->queryState($path, $raw, ['kind' => $f['query_kind'] ?? 'OTHER', ...(isset($f['query_total']) ? ['total' => $f['query_total']] : [])]);
        $eligibility = $this->indexEligibility($f['index']);
        $intent = $f['private'] ? 'PRIVATE' : ($f['redirect_target'] ? 'REDIRECT' : (in_array($f['status'], [404, 410], true) ? 'DO_NOT_CREATE' : ($f['utility'] ? 'UTILITY_ONLY' : ($eligibility['INDEX_ELIGIBLE'] && ! $f['is_demo'] ? 'INDEX' : 'NOINDEX'))));
        $status = $f['private'] ? 404 : ($f['redirect_target'] ? 301 : $f['status']);
        $canonical = $f['private'] || $status >= 400 || $f['redirect_target'] ? null : $f['canonical'];
        $redirect = $f['redirect_target'];
        $classification = null;
        if ($raw !== '' && ! $f['private'] && ! $f['redirect_target']) {
            $status = $query['status'];
            $classification = $query['facet_classification'];
            $canonical = $query['canonical_target'];
            $redirect = $query['redirect_target'];
            $intent = $status === 404 ? 'DO_NOT_CREATE' : ($redirect ? 'REDIRECT' : ($f['utility'] ? 'UTILITY_ONLY' : 'NOINDEX'));
        }
        $indexed = $intent === 'INDEX';
        $state = ['url' => $f['url'], 'page_id' => $f['page_id'], 'page_type' => $f['page_type'], 'state_type' => $raw !== '' ? 'QUERY_STATE' : ($f['private'] ? 'PRIVATE_CANDIDATE' : 'PREFERRED_PAGE'), 'index_intent' => $intent, 'canonical_target' => $canonical, 'redirect_target' => $redirect, 'robots_meta' => $indexed ? 'index,follow' : 'noindex,follow', 'crawl_policy' => $f['private'] ? 'NOT_APPLICABLE' : 'ALLOW', 'sitemap_included' => $this->sitemapEligibility(['public' => $f['index']['public'], 'status' => $status, 'index_eligible' => $indexed, 'noindex' => ! $indexed, 'canonical_self' => $canonical === $path, 'redirect' => (bool) $redirect, 'private' => $f['private'], 'is_demo' => $f['is_demo'], 'state_type' => $raw !== '' ? 'QUERY_STATE' : 'PREFERRED_PAGE']), 'reason' => $eligibility['hold_reasons'] ?: ['Explicit verified gates'], 'review_status' => 'POLICY_EVALUATION_ONLY', 'method_version' => $this->reference()['methodVersion'], 'http_status' => $status, 'facet_classification' => $classification];
        app(SourceContract::class)->parse((object) $state, $this->reference()['schema']);

        return $state;
    }

    public function prepareSitemapPlan(array $rows): array
    {
        $approved = [];
        foreach ($rows as $row) {
            if (! $this->sitemapEligibility($row['eligibility'])) {
                continue;
            }
            $family = $this->sitemapSegment($row['page_type']);
            $approved[$family] ??= ['family' => $family, 'path' => '/sitemap-'.$family.'.xml', 'urls' => []];
            $approved[$family]['urls'][] = $row['url'];
        }
        ksort($approved);
        $families = array_values($approved);
        foreach ($families as &$family) {
            $family['urls'] = array_values(array_unique($family['urls']));
            sort($family['urls']);
        }
        unset($family);

        return ['families' => $families, 'index_needed' => count($families) > 1, 'index_entries' => count($families) > 1 ? array_column($families, 'path') : [], 'public_files_created' => false, 'activation_requires_explicit_approval' => true];
    }
}
