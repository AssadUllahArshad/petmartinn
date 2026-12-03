<?php

namespace App\Domain\PrivateTemplates;

use App\Domain\Evidence\TruthPolicy;
use App\Domain\PageBriefs\BriefEngine;
use App\Domain\Suitability\DecisionEngine;

class PrivateRenderer
{
    public function __construct(private SafetyPolicy $safety, private BriefEngine $briefs, private DecisionEngine $engine) {}

    public function reference(): array
    {
        static $ref;

        return $ref ??= json_decode(file_get_contents(database_path('schema/private-templates-reference.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function render(array $context): array
    {
        $b = $context['brief'];
        $rebuilt = $this->briefs->generateBrief($context['input']);
        $hash = fn ($v) => $this->engine->fingerprint($v);
        if ($hash([...$b, 'boilerplate_forecast' => $rebuilt['boilerplate_forecast']]) !== $hash($rebuilt) || ! $this->briefs->auditBriefFacts($b, $context['input'])) {
            throw new \InvalidArgumentException('Brief integrity/provenance failure: regenerate from canonical inputs');
        }
        if (app(TruthPolicy::class)->timestamp($context['rendered_at']) === null) {
            throw new \InvalidArgumentException('Explicit valid rendering time required');
        }
        $family = $b['page_type'] === 'PRODUCT_REVIEW' ? 'PRODUCT_REVIEW_TEMPLATE' : $b['page_type'].'_TEMPLATE';
        $ref = $this->reference();
        $contracts = array_values(array_filter($ref['modules'], fn ($m) => $m['template_family'] === $family));
        if (! $contracts) {
            throw new \InvalidArgumentException('Unsupported template');
        }
        $e = fn ($v) => $this->safety->escape($v);
        $txt = fn ($s) => $this->safety->safeText($s, $b);
        $paragraph = fn ($s) => '<p>'.$txt($s).'</p>';
        $section = fn ($id, $title, $body) => '<section id="'.$e($id).'" data-module="'.$e($id).'"><h2>'.$txt($title).'</h2>'.$body.'</section>';
        $label = fn ($s) => str_replace('_', ' ', $s);
        $join = fn ($xs, $callback) => implode('', array_map($callback, $xs));
        $ids = array_column($context['input']['verified_records'], 'product_id');
        $commercial = in_array($b['page_type'], ['PRODUCT_REVIEW', 'COMPARISON'], true);
        $imageAttempts = $commercial ? array_values(array_filter($context['images'], fn ($i) => in_array($i['product_id'], $ids, true))) : [];
        $images = [];
        foreach ($imageAttempts as $image) {
            $p = collect($context['input']['verified_records'])->firstWhere('product_id', $image['product_id']);
            $valid = $this->safety->resolveImage($image, $image['product_id'], $p['variant'] ?? null, $context['rendered_at']);
            if ($valid) {
                $images[] = $valid;
            }
        }
        $ctaAttempts = $commercial ? array_values(array_filter($context['affiliates'], fn ($a) => in_array($a['product_id'], $ids, true))) : [];
        $ctas = array_values(array_filter(array_map(fn ($a) => $this->safety->resolveCta($a, $a['product_id'], $context['disclosure']), $ctaAttempts)));
        $linkResults = array_map(fn ($l) => ['link' => $l, 'href' => $this->safety->internalLink(collect($context['link_targets'])->firstWhere('id', $l['target_page_id']))], $b['internal_links']);
        $noConflict = ! collect($b['unknown_fields'])->contains(fn ($u) => $u['status'] === 'CONFLICT' && $u['decision_critical']);
        $rows = $b['table_rows'];
        $hasTable = collect($rows)->contains(fn ($r) => collect($r['cells'])->contains(fn ($c) => $c['status'] === 'VERIFIED'));
        $json = fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $jsonValue = fn ($v) => is_array($v) && array_is_list($v) ? '<ul class="values">'.$join($v, fn ($x) => '<li>'.$txt(is_string($x) ? $x : $json($x)).'</li>').'</ul>' : $txt(is_string($v) ? $v : $json($v));
        $table = function ($id, $title) use ($section, $e, $rows, $b, $txt, $label, $jsonValue, $join) {
            $controls = $headers = '';
            foreach ($rows[0]['cells'] as $i => $cell) {
                $controls .= '<a href="#'.$e($id).'-product-'.$i.'">Product '.chr(65 + $i).' column</a>';
                $name = collect($b['claims_allowed'])->first(fn ($a) => $a['product_id'] === $cell['product_id'] && $a['supporting_fields'][0] === 'model');
                $parts = $name ? explode(' = ', $name['claim']) : [];
                $headers .= '<th id="'.$e($id).'-product-'.$i.'" tabindex="-1" scope="col">'.$txt($name ? end($parts) : $cell['product_id']).'</th>';
            }
            $body = $join($rows, function ($r) use ($txt, $label, $join, $e, $jsonValue) {
                return '<tr><th scope="row">'.$txt($label($r['field'])).'</th>'.$join($r['cells'], function ($c) use ($r, $e, $jsonValue, $txt) {
                    $state = $this->safety->cellState($c['status'], $c['value']);

                    return '<td data-cell-state="'.$state.'" data-product="'.$e($c['product_id']).'" data-field="'.$e($r['field']).'" data-source-ids="'.$e(implode(' ', $c['source_ids'])).'"'.($state === 'NOT_VERIFIED' ? ' class="unknown"' : '').'>'.($state === 'NOT_VERIFIED' ? 'Not verified' : ($state === 'VERIFIED_FALSE' ? 'Verified false' : $jsonValue($c['value']).($c['unit'] ? ' '.$txt($c['unit']) : ''))).'</td>';
                }).'</tr>';
            });

            return $section($id, $title, '<p class="muted">Scroll horizontally or use the column links to see every product and verification state. Values apply to the exact stored variants.</p><nav class="column-controls" aria-label="Table columns"><a href="#'.$e($id).'-fields">Field names</a>'.$controls.'</nav><div class="table-scroll" role="region" aria-label="'.$e($title).'" tabindex="0"><table><caption>'.$txt($title).'</caption><thead><tr><th id="'.$e($id).'-fields" tabindex="-1" scope="col">Verified field</th>'.$headers.'</tr></thead><tbody>'.$body.'</tbody></table></div>');
        };
        $sizing = array_values(array_filter($b['claims_allowed'], fn ($c) => $c['rule'] === 'NUMERIC_GIRTH_INTERVAL'));
        $fit = array_values(array_filter($context['fit_evaluations'], fn ($f) => in_array($f['product_id'], $ids, true)));
        $result = fn ($id, $state, $reason, $html = '') => ['module_id' => $id, 'state' => $state, 'reason' => $reason, 'html' => $html];
        $decisions = [];
        foreach ($contracts as $contract) {
            $id = $contract['module_id'];
            $decisions[] = (function () use ($id, $context, $b, $images, $ctas, $noConflict, $hasTable, $table, $sizing, $fit, $linkResults, $result, $section, $paragraph, $e, $txt, $label, $join, $jsonValue) {
                if ($id === 'breadcrumbs') {
                    return $context['breadcrumbs'] ? $result($id, 'RENDER', 'Existing hierarchy only', '<nav aria-label="Breadcrumb"><ol class="crumbs">'.$join($context['breadcrumbs'], fn ($c) => '<li data-existing-path="'.$e($c['path']).'">'.$txt($c['label']).'</li>').'</ol></nav>') : $result($id, 'OMIT', 'No verified route hierarchy');
                }
                if ($id === 'identity') {
                    return $result($id, 'RENDER', 'Validated brief title/intent only', '<h1>'.$txt($b['h1']).'</h1>');
                }
                if ($id === 'image') {
                    return $images ? $result($id, 'RENDER', 'Verified exact variant and cleared image evidence', $section($id, 'Product identification', $join($images, fn ($i) => '<img src="'.$e($i['source']).'" alt="'.$txt($i['alt']).'" width="640" height="480">'))) : $result($id, 'OMIT', 'No cleared exact-variant image; no substitute photo');
                }
                if (in_array($id, ['snapshot', 'shared_attributes', 'source_context'], true)) {
                    return ! $noConflict ? $result($id, 'BLOCKED', 'Decision-critical source conflict') : ($hasTable ? $result($id, 'RENDER', 'Verified source cells plus explicit unknowns', $table($id, $id === 'source_context' ? 'Verified model-specific research inputs' : ($id === 'shared_attributes' ? 'Shared verified attributes' : 'Verified product snapshot'))) : $result($id, 'OMIT', 'No source-backed table inputs'));
                }
                if ($id === 'differences') {
                    return $b['key_differences'] ? $result($id, 'RENDER', 'Verified decision differences only', $section($id, 'Documented differences', '<div class="facts">'.$join($b['key_differences'], fn ($d) => '<div class="fact"><h3>'.$txt($label($d['attribute'])).'</h3><p>Product A: '.$jsonValue($d['product_a_value']).'</p><p>Product B: '.$jsonValue($d['product_b_value']).'</p>'.$paragraph($d['why_difference_matters']).'</div>').'</div>')) : $result($id, 'OMIT', 'No source-backed comparison differences in this brief');
                }
                if ($id === 'product_summaries') {
                    return $result($id, 'OMIT', 'Exact identities already retained in table columns; no repetitive summary prose');
                }
                if ($id === 'sizing') {
                    return $sizing ? $result($id, 'RENDER', 'Same-unit sourced intervals; no breed or body-fit inference', $section($id, 'Verified variant sizing', $join($sizing, fn ($c) => $paragraph($c['claim'])))) : $result($id, 'OMIT', 'No verified applicable dimensional interval');
                }
                if (in_array($id, ['not_ideal', 'who_should_skip'], true)) {
                    if ($id === 'who_should_skip') {
                        return $result($id, 'OMIT', 'Avoid duplicate interval-limit section');
                    }
                    $exclusions = array_values(array_filter($b['who_should_avoid'], fn ($w) => $w['status'] === 'DERIVED_VARIANT_LIMIT'));

                    return $exclusions ? $result($id, 'RENDER', 'Transparent interval limit only', $section($id, 'Verified interval limitation', $join($exclusions, fn ($x) => $paragraph($x['description'])))) : $result($id, 'OMIT', 'No verified exclusions; do not invent negatives');
                }
                if ($id === 'use_case_fit') {
                    return $fit ? $result($id, 'RENDER', 'Historical scoped Step 5 diagnostics; no active recommendation or numeric score', $section($id, 'Eligibility evidence — diagnostic only', $paragraph('Historical evaluations below are not current suitability recommendations. A feature-design pass does not establish individual fit or control effectiveness.').$join($fit, fn ($f) => '<div class="fact"><h3>'.$txt($label($f['scope'])).'</h3><p class="module-state">'.$txt($f['eligibility']).'</p><p>Confidence: '.$txt($f['confidence']).'</p><p>Missing inputs: '.$txt(implode(', ', $f['missing']) ?: 'None for this limited historical screen').'</p><p>Evidence scope: '.$txt(implode('; ', array_slice($f['reasons'], 0, 2))).'</p><p>Recorded '.$e($f['calculated_at']).'</p></div>'))) : $result($id, 'OMIT', 'No Step 5 evidence applies');
                }
                if ($id === 'faq') {
                    return $b['faq'] ? $result($id, 'RENDER', 'Only brief answers with verified claim references', $section($id, 'Questions answered by the sources', $join($b['faq'], fn ($f) => '<details><summary>'.$txt($f['question']).'</summary>'.$paragraph($f['answer']).'</details>'))) : $result($id, 'OMIT', 'No supported answer; no automatic FAQ fill');
                }
                if ($id === 'sources') {
                    return $b['source_notes'] ? $result($id, 'RENDER', 'Referenced source types, dates and scope', $section($id, 'Sources and verification', $paragraph('Research uses manufacturer documentation. Editorial assessment remains unapproved; design facts are not performance testing.').'<ul class="source-list">'.$join($b['source_notes'], fn ($s) => '<li>'.($this->safety->sourceHref($s['url']) ? '<a href="'.$e($s['url']).'" rel="noopener noreferrer">'.$txt($s['source']).'</a>' : $txt($s['source'])).'<p class="muted">Verified '.$e($s['verified_at'] ? substr($s['verified_at'], 0, 10) : 'date not verified').'; model-specific documentation.</p></li>').'</ul>')) : $result($id, 'OMIT', 'No supported source-backed content for this scope');
                }
                if ($id === 'cta') {
                    return $ctas ? $result($id, 'RENDER', 'Active mapped existing /go flow', $section($id, 'Merchant link', $join($ctas, fn ($c) => '<a class="cta" data-affiliate="true" href="'.$e($c['href']).'" rel="'.$e($c['rel']).'">'.$txt($c['text']).'</a>'))) : $result($id, 'OMIT', 'No active valid mapped destination; do not render dead CTA');
                }
                if ($id === 'disclosure') {
                    return $ctas && $context['disclosure'] ? $result($id, 'RENDER', 'Provided disclosure accompanies active CTA', $section($id, 'Affiliate disclosure', $paragraph($context['disclosure']))) : $result($id, 'OMIT', 'No active monetized CTA');
                }
                if (in_array($id, ['alternatives', 'alternative_paths'], true)) {
                    return collect($b['alternatives'])->contains(fn ($a) => $a['status'] === 'VERIFIED') ? $result($id, 'EDITOR_REVIEW', 'Verified relationship alone still needs a reviewed page-specific interpretation') : $result($id, 'OMIT', 'No verified reviewed alternative; pending records never become recommendations');
                }
                if (in_array($id, ['comparison_opportunity', 'related_reviews', 'relevant_comparisons', 'commercial_pages'], true)) {
                    $relevant = array_values(array_filter($linkResults, function ($x) use ($id, $context) {
                        $p = collect($context['input']['internal_graph_context']['pages'])->firstWhere('page_id', $x['link']['target_page_id']);

                        return in_array($id, ['comparison_opportunity', 'relevant_comparisons'], true) ? ($p['page_type'] ?? null) === 'COMPARISON' : (($p['page_type'] ?? null) === ($id === 'related_reviews' ? 'PRODUCT_REVIEW' : 'BEST_FOR'));
                    }));
                    if (! $relevant) {
                        return $result($id, 'OMIT', 'No contextual relationship');
                    }
                    $available = array_values(array_filter($relevant, fn ($x) => $x['href'] !== null));

                    return $available ? $result($id, 'RENDER', 'Explicit private fixture destination exists', $section($id, 'Related private decisions', '<ul>'.$join($available, fn ($x) => '<li><a href="'.$e($x['href']).'">'.$txt($x['link']['suggested_anchor']).'</a></li>').'</ul>')) : $result($id, 'UNKNOWN_STATE', 'Context exists, all targets are unpublished; no active href', $section($id, 'Planned related decisions', '<ul>'.$join($relevant, fn ($x) => '<li>'.$txt($x['link']['suggested_anchor']).' — planned, not available as a published page</li>').'</ul>'));
                }
                if ($id === 'limitations') {
                    return $result($id, 'RENDER', 'Actual unresolved critical scope', $section($id, 'Decision limits', $paragraph('Individual fit and final editorial conclusions remain unverified. See the missing-evidence diagnostic before interpreting the documented differences.')));
                }
                if ($id === 'selection_method' && $b['best_for_readiness']) {
                    $r = $b['best_for_readiness'];

                    return $result($id, 'UNKNOWN_STATE', 'No qualified method/set; diagnostic counts only', $section($id, 'Selection readiness — blocked', '<dl><dt>Minimum eligible distinct products</dt><dd>'.$r['minimum_verified_products'].'</dd><dt>Known real product identities</dt><dd>'.$r['currently_verified_products'].'</dd><dt>Qualified members</dt><dd>'.$r['currently_eligible_products'].'</dd><dt>Method state</dt><dd>'.$txt($r['use_case_method_status']).'</dd></dl>'.$paragraph('Ranking module blocked. No qualified shortlist or recommendations are shown.')));
                }
                if ($id === 'method_version') {
                    return $result($id, 'RENDER', 'Audit version, not approval', $section($id, 'Method context', $paragraph($b['method_version'])));
                }
                if (in_array($id, ['qualified_products', 'excluded_products', 'comparison_table', 'qualification_reasons', 'best_by_scenario', 'eligibility_requirements', 'who_not_for'], true)) {
                    return $result($id, 'BLOCKED', 'No ready scope-specific method or eligible product set');
                }
                if (in_array($id, ['pros', 'cons', 'dimensions', 'definition', 'decision_steps', 'verified_criteria', 'mistakes', 'choice_changes'], true)) {
                    return $result($id, 'OMIT', 'No approved page-specific editorial payload; no filler');
                }

                return $result($id, 'EDITOR_REVIEW', 'Approved verdict/advantage/audience/teaching prose absent; no runtime synthesis');
            })();
        }
        $active = array_values(array_filter($decisions, fn ($m) => $m['html'] !== ''));
        $bodyModules = array_values(array_filter($active, fn ($m) => ! in_array($m['module_id'], ['identity', 'breadcrumbs'], true)));
        $missing = array_map(fn ($u) => $label($u['field']), $b['unknown_fields']);
        $gates = array_map($label, array_keys(array_filter($b['qa_gates'], fn ($v) => $v !== 'PASS')));
        $diagnostics = '<aside class="notice" aria-labelledby="diagnostic-heading"><h2 id="diagnostic-heading">Not ready for publication</h2><p><strong>PRIVATE PREVIEW · EDITORIAL REVIEW REQUIRED</strong></p><p>Brief state: '.$e($b['brief_status']).'. No publication, indexing or content approval is granted.</p><p>Blocking gates: '.$e(implode(', ', $gates)).'</p><p>Blocked claims: '.count($b['claims_blocked']).' prohibited assertions withheld.</p><details><summary>Missing data ('.count($missing).')</summary><ul class="diagnostic-list">'.$join($missing, fn ($f) => '<li>'.$txt($f).'</li>').'</ul></details></aside>';
        $content = '<a class="skip" href="#main">Skip to content</a><div class="wrap"><header><p class="badge">PRIVATE PREVIEW</p>'.$join(array_values(array_filter($active, fn ($m) => in_array($m['module_id'], ['identity', 'breadcrumbs'], true))), fn ($m) => $m['html']).'</header>'.$diagnostics.'<nav class="toc" aria-label="Preview sections"><ul>'.$join($bodyModules, fn ($m) => '<li><a href="#'.$e($m['module_id']).'">'.$txt($label($m['module_id'])).'</a></li>').'</ul></nav><main id="main" tabindex="-1">'.$join($bodyModules, fn ($m) => $m['html']).'</main><footer>Private diagnostic fixture. Template '.$e($ref['templateVersion']).'.</footer></div>';
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow"><meta name="description" content="Private diagnostic evidence preview. Not approved for publication."><title>Private preview — '.$txt($b['title']).'</title><style>'.$ref['previewCss'].'</style></head><body>'.$content.'</body></html>';
        $visibleUnique = collect($b['unique_value_modules'])->contains(fn ($m) => $m['status'] === 'AVAILABLE_DIAGNOSTIC') && collect($decisions)->contains(fn ($m) => in_array($m['module_id'], ['snapshot', 'shared_attributes', 'source_context', 'sizing', 'differences'], true) && $m['state'] === 'RENDER');
        $schemas = [];
        foreach (['BreadcrumbList', 'Product', 'Review', 'FAQPage'] as $type) {
            $visible = match ($type) {
                'BreadcrumbList' => collect($decisions)->contains(fn ($m) => $m['module_id'] === 'breadcrumbs' && $m['state'] === 'RENDER'), 'Product' => $commercial && $hasTable, 'Review' => false, default => collect($decisions)->contains(fn ($m) => $m['module_id'] === 'faq' && $m['state'] === 'RENDER')
            };
            $sourced = $type === 'BreadcrumbList' ? $visible && collect($context['breadcrumbs'])->every(fn ($c) => preg_match('~^/(?!/)~', $c['path'])) : $visible && count($b['claims_allowed']) > 0;
            $schemas[] = ['schema_type_candidate' => $type, 'visible_support' => $visible, 'source_support' => $sourced, 'schema_eligible' => false, 'reason' => ! $visible ? 'INSUFFICIENT_VISIBLE_SUPPORT' : (! $sourced ? 'SOURCE_SUPPORT_MISSING' : 'PRIVATE_BLOCKED_BRIEF_NO_PUBLIC_SCHEMA_AUTHORIZATION')];
        }
        $provenance = [];
        foreach ($b['table_rows'] as $r) {
            foreach ($r['cells'] as $c) {
                $p = collect($context['input']['verified_records'])->firstWhere('product_id', $c['product_id']);
                $f = $p ? collect($p['facts'])->firstWhere('field', $r['field']) : null;
                $s = collect($context['input']['source_records'])->firstWhere('id', $f['source_id'] ?? null);
                $known = $c['status'] === 'VERIFIED';
                $provenance[] = ['product_id' => $c['product_id'], 'field' => $r['field'], 'rendered_state' => $this->safety->cellState($c['status'], $c['value']), 'source_ids' => $c['source_ids'], 'verified_at' => $c['verified_at'], 'confidence' => $known ? ($f['confidence'] ?? null) : null, 'source_type' => $known ? ($s['sourceType'] ?? null) : null, 'observation_id' => $known ? ($f['observation_id'] ?? null) : null];
            }
        }

        return ['page_id' => $b['page_id'], 'template_family' => $family, 'template_version' => $ref['templateVersion'], 'brief_version' => $b['generator_version'], 'brief_hash' => $hash($b), 'data_verified_at' => $b['evidence_summary']['last_verified'], 'rendered_at' => $context['rendered_at'], 'preview_status' => $visibleUnique ? 'PREVIEW_PARTIAL' : 'PREVIEW_BLOCKED', 'brief_status' => $b['brief_status'], 'publication_status' => 'UNCHANGED_PRIVATE', 'index_status' => 'UNCHANGED', 'modules' => $decisions, 'schemas' => $schemas, 'provenance' => $provenance, 'visible_unique_value' => $visibleUnique, 'unique_value_result' => $visibleUnique ? 'VALUE_RENDER_PASS' : 'VALUE_RENDER_FAIL', 'counts' => ['rendered' => collect($decisions)->where('state', 'RENDER')->count(), 'omitted' => collect($decisions)->where('state', 'OMIT')->count(), 'blocked' => collect($decisions)->whereIn('state', ['BLOCKED', 'EDITOR_REVIEW'])->count(), 'unknown_modules' => collect($decisions)->where('state', 'UNKNOWN_STATE')->count(), 'unknown_cells' => collect($provenance)->where('rendered_state', 'NOT_VERIFIED')->count(), 'blocked_claims_prevented' => count($b['claims_blocked']), 'images' => count($images), 'images_prevented' => count($imageAttempts) - count($images), 'ctas' => count($ctas), 'ctas_prevented' => count($ctaAttempts) - count($ctas), 'private_links' => collect($linkResults)->filter(fn ($l) => $l['href'] !== null)->count(), 'links_prevented' => collect($linkResults)->filter(fn ($l) => $l['href'] === null)->count()], 'html' => $html, 'structure_hash' => $hash(['decisions' => $decisions, 'html' => $html]), 'publicly_publishable' => false];
    }
}
