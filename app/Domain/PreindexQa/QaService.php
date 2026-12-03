<?php

namespace App\Domain\PreindexQa;

use App\Domain\Editorial\ResearchLibrary;
use App\Domain\Evidence\TruthPolicy;
use App\Domain\PageBriefs\BriefEngine;
use App\Domain\PrivateTemplates\PreviewService;

class QaService
{
    public function __construct(private ResearchLibrary $library, private QaPolicy $policy, private BriefEngine $briefs) {}

    private function read(string $path): mixed
    {
        return json_decode(json_encode($this->library->read($path), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    public function build(string $asOf): array
    {
        $run = $this->read('docs/data-governance/2026-11-01/step-9/RUN.json');

        return $this->evaluate($asOf, app(PreviewService::class)->build($run['rendered_at']));
    }

    /** Evaluate diagnostics only. Archived browser/control evidence never grants current launch authority. */
    public function evaluate(string $asOf, array $replay): array
    {
        $now = app(TruthPolicy::class)->timestamp($asOf);
        if ($now === null) {
            throw new \InvalidArgumentException('Explicit valid review time required');
        }
        $root = 'docs/data-governance/2026-11-01/';
        $browser = $this->read($root.'step-13/BROWSER-QA.json');
        $repetition = $this->read($root.'step-9/DUPLICATION.json');
        $links = $this->read($root.'step-10/COVERAGE.json');
        $policy = $this->read($root.'step-12/SCHEMA-AFFILIATE-POLICY.json');
        $candidates = $this->read('STEP-6-PAGE-MANIFEST.json');
        $controls = $this->read($root.'step-13/PUBLIC-QA.json');
        $result = [];
        foreach ($candidates as $c) {
            $ctx = collect($replay['contexts'])->first(fn ($ctx) => $ctx['brief']['page_id'] === $c['page_id']);
            $p = collect($replay['previews'])->firstWhere('page_id', $c['page_id']);
            if (! $ctx || ! $p) {
                throw new \InvalidArgumentException('Missing canonical candidate preview');
            }
            $b = $ctx['brief'];
            $dup = collect($repetition)->firstWhere('page_id', $c['page_id']);
            $coverage = collect($links)->firstWhere('page_id', $c['page_id']);
            $measured = collect($browser['previews'])->firstWhere('page_id', $c['page_id']);
            $money = collect($policy['candidates'])->firstWhere('page_id', $c['page_id']);
            $e = fn ($file) => $file.'#'.$c['page_id'];
            $observations = [];
            $put = function ($gate, $status, $reason, $fix, $owner, $evidence, $detail = null) use (&$observations) {
                $observations[$gate] = ['status' => $status, 'reason' => $reason, 'required_fix' => $fix, 'owner' => $owner, 'evidence' => $evidence, ...($detail !== null ? ['detail' => $detail] : [])];
            };
            $brief = $e('STEP-8-BRIEFS.json');
            $preview = $e($root.'step-9/PREVIEWS.json');
            $candidate = $e('STEP-6-PAGE-MANIFEST.json');
            $put('INTENT_GATE', 'HOLD', 'Distinct teaching/decision job and provisional canonical owner are recorded, but localized U.S. SERP support and original-library reconciliation remain unconfirmed.', 'Editorial/SEO reconciliation of actual intent evidence; preserve geographic confidence limitation', 'SEO', [$candidate, 'docs/data-governance/2026-10-31/step-4/SUMMARY.json']);
            $put('DATA_GATE', 'FAIL', 'Decision-critical inputs remain unresolved: '.implode('; ', $c['missing_critical_fields']), "Resolve this family's exact missing inputs; do not import irrelevant product fields into guides", 'DATA', [$candidate, $brief]);
            $comparative = $c['page_type'] === 'COMPARISON' && count($b['key_differences']) > 0 && collect($p['modules'])->contains(fn ($m) => $m['module_id'] === 'differences' && $m['state'] === 'RENDER');
            $put('UNIQUE_VALUE_GATE', $comparative ? 'PASS' : ($c['page_type'] === 'PRODUCT_REVIEW' ? 'HOLD' : 'FAIL'), $comparative ? 'Two source-backed comparative differences are visible; this limited value is not a complete reviewed choice recommendation.' : ($c['page_type'] === 'PRODUCT_REVIEW' ? 'Exact snapshot/sizing provide diagnostic value, but original review decision analysis/tradeoffs are absent.' : 'Distinct guide instructions or a qualified selection module are not rendered; model-source inputs alone do not answer the job.'), $comparative ? 'Preserve scoped comparative facts; complete missing decision analysis separately' : 'Provide source-backed page-specific decision/teaching value without boilerplate', 'EDITORIAL', [$brief, $preview], $comparative ? 'COMPARATIVE' : 'AVAILABLE_DIAGNOSTIC_ONLY');
            $put('DUPLICATION_GATE', 'HOLD', $dup['status'] === 'HIGH_REPETITION_RISK' ? 'Unresolved high-repetition case; role-separation planning is not measured resolution.' : 'Pair comparison has no high same-family overlap measurement, but non-data prose/conclusion and library overlap still require review.', 'Review data/non-data prose, table, FAQ and conclusion overlap; document separate roles or explicitly approve merge/module-only decision', 'EDITORIAL', [$e($root.'step-9/DUPLICATION.json'), $root.'step-10/ROLE-SEPARATION.json']);
            $truth = $this->briefs->auditBriefFacts($b, $ctx['input']) && $p['counts']['ctas'] === 0 && ! str_contains($p['html'], 'application/ld+json');
            $put('TRUTH_GATE', $truth ? 'PASS' : 'FAIL', $truth ? 'Current diagnostic claims replay from exact source records; unknowns remain explicit and unsupported claims/rankings are withheld.' : 'Provenance or safe-withholding check failed.', 'Retain claim IDs and exact scoped sources; reject any unsupported decisive assertion', 'DATA', [$brief, $preview]);
            $hasSources = count($c['source_coverage']['available_source_ids']) > 0;
            $put('SOURCE_GATE', $hasSources ? 'HOLD' : 'FAIL', $hasSources ? 'Exact-model sources support scoped facts, but launch coverage/variant-specific instruction and editorial requirements remain incomplete.' : 'No applicable authoritative guide sources are attached.', 'Verify '.implode('; ', $c['source_coverage']['missing_requirements']), 'DATA', [$candidate, $brief]);
            $put('INTERNAL_LINK_GATE', 'HOLD', 'Meaningful planned inbound '.count($coverage['meaningful_planned_inbound']).'; actual crawlable candidate inbound '.$coverage['current_live_crawlable_inbound'].'. Planned links are not live launch coverage.', 'Prepare independently approved real inbound and next-decision activation after targets are publishable; do not activate now', 'SEO', [$e($root.'step-10/COVERAGE.json'), $root.'step-10/EDGES.json']);
            $control = collect($controls['candidate_paths'])->firstWhere('candidate_id', $c['page_id']);
            $safe = ($control['status'] ?? null) === 404 && $control['noindex'] && $control['canonical'] === null && ! $control['linked_publicly'];
            $put('INDEX_CONTROL_GATE', $safe ? 'PASS' : 'HOLD', 'Private 404/noindex, no public canonical, absent sitemap and explicit future ownership are consistent with the intended current state. This is not index approval.', 'Rerun on any ownership, canonical, route, parameter, robots or sitemap change', 'SEO', [$e($root.'step-11/INDEX-POLICY.json'), 'STEP-11-VALIDATION.md', 'STEP-12-VALIDATION.md', $e($root.'step-13/PUBLIC-QA.json')]);
            $put('SCHEMA_GATE', 'PASS', 'No active schema is required in a private diagnostic; safe omission passes, independently of content/index readiness.', 'Recheck any actual schema activation against visible source-backed fields', 'ENGINEERING', [$e($root.'step-12/SCHEMA-AFFILIATE-POLICY.json')], 'PASS_NOT_REQUIRED');
            $put('UX_GATE', 'FAIL', 'Safe diagnostic layout is not launch UX: an approved early answer/verdict and substantive teaching/decision body are absent.', 'Complete the actual answer and family decision modules; remove diagnostic/placeholder presentation only in a later approved launch build', 'EDITORIAL', [$preview]);
            $mobile = $measured['layout_pass'] ?? false;
            $put('MOBILE_GATE', $mobile ? 'PASS' : 'HOLD', $mobile ? 'Measured current private layout at 375px and 768px: headings, tables, safe omitted CTA/images and links fit; table overflow is contained.' : 'Fresh browser evidence missing or failed.', 'Rerun representative mobile layouts when final content/images/CTA change', 'ENGINEERING', [$e($root.'step-13/BROWSER-QA.json')]);
            $accessible = $measured['accessibility_pass'] ?? false;
            $put('ACCESSIBILITY_GATE', $accessible ? 'PASS' : 'HOLD', $accessible ? 'Current headings, table headers, link names, skip-link keyboard focus, image omission/alt and tested design-token contrast pass sampled checks.' : 'Accessibility evidence is missing or requires investigation.', 'Verify final content and dynamic controls; sampled checks are not a complete WCAG certification', 'ENGINEERING', [$e($root.'step-13/BROWSER-QA.json')]);
            $dates = array_column($b['claims_allowed'], 'verified_at');
            $fresh = count($dates) && collect($dates)->every(function ($date) use ($now) {
                $at = app(TruthPolicy::class)->timestamp($date);

                return $at !== null && $at <= $now && $now - $at < 365 * 86400000;
            });
            $put('FRESHNESS_GATE', $fresh ? 'PASS' : 'HOLD', $fresh ? 'Visible stable model facts have valid recent verification dates; no price/rating/availability state is rendered.' : 'No applicable dated source evidence establishes freshness for the missing guide/selection data.', 'Recheck volatile data on expiry; obtain dates for required new sources without fake build freshness', 'DATA', [$brief]);
            $imageRequired = $c['image_requirement'] === 'IMAGE_REQUIRED';
            $put('IMAGE_GATE', $imageRequired ? 'HOLD' : 'NOT_APPLICABLE', $imageRequired ? 'Exact review image rights remain unresolved; do not substitute a photo.' : 'Product images are optional/not required for this family; no unlicensed image is rendered.', 'Verify exact image/model rights where required; leave guides independent of product images', 'OWNER', [$candidate, $e($root.'step-12/SCHEMA-AFFILIATE-POLICY.json')], $imageRequired ? 'HOLD_RIGHTS' : ($c['image_requirement'] === 'IMAGE_OPTIONAL' ? 'PASS_OPTIONAL' : 'NOT_APPLICABLE'));
            $commercial = $money['monetization'] !== 'NOT_MONETIZED';
            $put('AFFILIATE_GATE', $commercial ? 'HOLD' : 'NOT_APPLICABLE', $commercial ? 'No active approved merchant action; two real product URLs remain missing, while Best-for has no eligible product set. Missing URL does not independently block editorial index readiness.' : 'This guide is not monetized; no affiliate URL is required.', 'Owner may supply exact legitimate URLs later; verify mapping/activity without changing suitability/rank', 'OWNER', [$e($root.'step-12/SCHEMA-AFFILIATE-POLICY.json')], $commercial ? 'HOLD_LINK_NEEDED' : 'PASS_NOT_REQUIRED');
            $put('DISCLOSURE_GATE', $commercial ? 'HOLD' : 'NOT_APPLICABLE', $commercial ? 'Owner-dependent disclosure/program wording remains under review; no CTA is proposed for current launch.' : 'No paid action; affiliate disclosure is not applicable to this plan.', 'Genuine owner/policy approval and near-action placement before monetized launch; never auto-approve', 'LEGAL/POLICY', [$e($root.'step-12/SCHEMA-AFFILIATE-POLICY.json')]);
            $put('EDITORIAL_GATE', 'HOLD', 'All ten briefs still require actual editorial review; no owner/editor approval is recorded.', 'Named editorial review of the finished source-backed content and documented approval', 'EDITORIAL', [$brief, $preview]);
            $put('YMYL_REVIEW_GATE', $c['medical_review_required'] ? 'HOLD' : 'NOT_APPLICABLE', $c['medical_review_required'] ? 'Professional review required and not verified.' : 'Current scoped nonmedical equipment/guide plan does not require medical review; any new medical claims trigger recheck.', 'If professional review becomes applicable, require qualified real review and keep out of launch cohort', 'PROFESSIONAL_REVIEW', [$candidate]);
            $qa = $this->policy->evaluateQa(['candidate_id' => $c['page_id'], 'family' => $c['page_type'], 'observations' => $observations, 'editorial_approval_verified' => false, 'index_approval_verified' => false, 'route_prepared' => false, 'index_controls_intentional' => true, 'professional_review_required' => $c['medical_review_required'], 'image_required' => $imageRequired, 'monetized_launch_requested' => false, 'commercial_plan' => $commercial]);
            $priority = $c['priority'] === 'P0' && $c['page_type'] === 'GUIDE' || $c['page_type'] === 'COMPARISON' ? 'P0_FIX_FIRST' : ($c['page_type'] === 'PRODUCT_REVIEW' ? 'P1_FIX_NEXT' : ($c['page_type'] === 'BEST_FOR' ? 'HOLD_LONG_TERM' : 'P2_LATER'));
            $result[] = [...$qa, 'template_version' => $p['template_version'], 'brief_version' => $p['brief_version'], 'data_verified_at' => $p['data_verified_at'], 'reviewed_at' => $asOf, 'title' => $b['title'], 'primary_query' => $c['primary_query'], 'original_priority' => $c['priority'], 'rework_priority' => $priority, 'rework_basis' => match ($priority) {
                'P0_FIX_FIRST' => 'Existing P0, strong contextual graph support and reusable factual teaching/comparison value; judgment, not a traffic/revenue forecast', 'P1_FIX_NEXT' => 'Two exact identities exist, but required image rights and original editorial tradeoffs add dependencies', 'HOLD_LONG_TERM' => 'Best-for lacks approved method and qualified product inventory', default => 'New family sources and teaching value are absent; retain as longer-term supporting intent'
            }, 'original_brief_blockers' => $c['missing_critical_fields'], 'source_gaps' => $c['source_coverage']['missing_requirements'], 'planned_inbound' => count($coverage['meaningful_planned_inbound']), 'live_inbound' => $coverage['current_live_crawlable_inbound'], 'repetition_status' => $dup['status'], 'repetition_metric_scope' => 'Existing diagnostic/data module five-word overlap, NOT a pure non-data prose percentage; >40% is an internal review signal, not Google policy', 'non_data_prose_review' => 'Not completed: original body/conclusions are not written; no fabricated repetition percentage', 'comparison_differences' => count($b['key_differences']), 'best_for' => $c['best_for'], 'public_state' => ['PUBLIC' => false, 'INDEX' => false, 'SITEMAP' => false, 'SCHEMA_ACTIVE' => false, 'PUBLIC_CTA' => false]];
        }

        return $result;
    }
}
