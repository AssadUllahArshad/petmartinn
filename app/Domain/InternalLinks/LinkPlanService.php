<?php

namespace App\Domain\InternalLinks;

use App\Domain\Editorial\ResearchLibrary;
use App\Domain\Evidence\TruthPolicy;
use App\Domain\PrivateTemplates\PreviewService;
use App\Domain\PrivateTemplates\PrivateRenderer;
use App\Domain\ProductRelationships\RelationshipService;
use App\Domain\Suitability\DecisionEngine;
use App\Models\Category;
use App\Models\Content;

class LinkPlanService
{
    public function __construct(private ResearchLibrary $library, private LinkEngine $engine, private LinkPolicy $policy, private PrivateRenderer $renderer) {}

    private function read(string $path): mixed
    {
        return json_decode(json_encode($this->library->read($path), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    public function build(string $asOf): array
    {
        $run = $this->read('docs/data-governance/2026-11-01/step-9/RUN.json');
        $previous = app(PreviewService::class)->build($run['rendered_at']);
        if (app(DecisionEngine::class)->fingerprint($previous) !== $run['result_hash']) {
            throw new \RuntimeException('Step 9 inputs changed; revalidation required');
        }

        return $this->plan($asOf, $previous, app(RelationshipService::class)->build($asOf));
    }

    public function step9ContextAdapter(array $context, array $selection): array
    {
        if ($context['brief']['page_id'] !== $selection['page_id']) {
            throw new \InvalidArgumentException('Wrong page/link context');
        }
        $choices = [...$selection['parent_links'], ...$selection['sibling_links'], ...$selection['entity_links'], ...$selection['comparison_links'], ...$selection['supporting_guides'], ...$selection['methodology_links']];
        $context['link_targets'] = array_map(fn ($l) => ['id' => $l['target_page_id'], 'state' => collect($choices)->contains(fn ($c) => $c['target_page_id'] === $l['target_page_id'] && $c['render_state'] === 'PLANNED_PRIVATE') ? 'PLANNED' : 'BLOCKED', 'private_file' => null], $context['brief']['internal_links']);

        return $context;
    }

    /** Pure private planning; caller-supplied snapshots grant no approval or public link activation. */
    public function plan(string $asOf, array $previous, array $relationship): array
    {
        if (app(TruthPolicy::class)->timestamp($asOf) === null) {
            throw new \InvalidArgumentException('Explicit valid planning time required');
        }
        $base = 'docs/data-governance/2026-11-01/';
        $pages = $this->read('STEP-6-PAGE-MANIFEST.json');
        $oldEdges = $this->read('docs/data-governance/2026-10-31/step-6/LINK-EDGES.json');
        $run = $this->read($base.'step-9/RUN.json');
        $crawl = $this->read($base.'step-10/CURRENT-SITE-CRAWL.json');
        $liveNode = function ($id, $title, $path, $parent) use ($crawl) {
            $c = collect($crawl['records'])->firstWhere('requested_path', $path);
            $status = $c['http_status'] ?? null;

            return ['page_id' => $id, 'page_type' => 'CATEGORY_HUB', 'title' => $title, 'path' => $path, 'status' => $status === 200 ? 'PUBLIC_LIVE' : ($status !== null && $status >= 400 ? 'MISSING' : 'PLANNED'), 'public_page' => $status === 200, 'blocked' => $status !== 200, 'candidate' => false, 'is_demo' => false, 'noindex' => $c['noindex'] ?? null, 'http_status' => $status, 'redirect_to' => count($c['redirects'] ?? []) ? $c['final_path'] : null, 'parent_id' => $parent, 'entity_ids' => [], 'product_family' => null, 'user_job' => 'Find actual relevant editorial decisions within this existing topic', 'created_from' => ['Category/path inventory', 'CURRENT-SITE-CRAWL.json#'.$path]];
        };
        $hubIds = array_map(fn ($p) => preg_replace('/^hub:/', '', $p['parent_page_id']), $pages);
        $categories = Category::orderBy('id')->get()->filter(fn ($c) => in_array($c->id, $hubIds, true));
        $nodes = [$liveNode('site:home', 'Home', '/', null), $liveNode('hub:demo-dogs', 'Dogs', '/dogs', 'site:home')];
        foreach ($categories as $category) {
            $nodes[] = $liveNode('hub:'.$category->id, $category->name, $category->path, $category->parentId ? 'hub:'.$category->parentId : 'site:home');
        }
        foreach ($pages as $p) {
            $preview = collect($previous['previews'])->firstWhere('page_id', $p['page_id']);
            if (! $preview) {
                throw new \InvalidArgumentException('Missing canonical preview');
            }
            $nodes[] = ['page_id' => $p['page_id'], 'page_type' => $p['page_type'], 'title' => $p['primary_query'], 'path' => $p['provisional_slug'], 'status' => $preview['preview_status'] === 'PREVIEW_PARTIAL' ? 'PRIVATE_PARTIAL' : 'PRIVATE_BLOCKED', 'public_page' => false, 'candidate' => true, 'blocked' => true, 'is_demo' => false, 'noindex' => true, 'http_status' => null, 'redirect_to' => null, 'parent_id' => $p['parent_page_id'], 'entity_ids' => array_values(array_filter([$p['entity_a'], $p['entity_b']], fn ($id) => $id !== null && $id !== '')), 'product_family' => $p['product_family'], 'user_job' => $p['user_job'], 'created_from' => ['STEP-6-PAGE-MANIFEST.json#'.$p['page_id'], 'STEP-9-PREVIEWS#'.$p['page_id']]];
        }
        $methodology = Content::find('methodology-private-p27');
        if ($methodology) {
            $nodes[] = ['page_id' => $methodology->id, 'page_type' => 'METHODOLOGY', 'title' => 'how we evaluate pet products', 'path' => '/how-we-review-products', 'status' => 'PRIVATE_BLOCKED', 'public_page' => false, 'candidate' => false, 'blocked' => true, 'is_demo' => false, 'noindex' => true, 'http_status' => null, 'redirect_to' => null, 'parent_id' => 'site:home', 'entity_ids' => [], 'product_family' => null, 'user_job' => 'Understand evidence collection and comparison limits', 'created_from' => ['Existing private P2.7 methodology Content owner']];
        }
        $get = fn ($q) => collect($pages)->firstWhere('primary_query', $q);
        $a = $get('ruffwear front range harness review');
        $b = $get('ruffwear web master dog harness with handle review');
        $cmp = $get('ruffwear front range vs web master');
        $measure = $get('how to measure a dog for a harness');
        $care = $get('how to clean a dog harness');
        $clips = $get('front clip vs back clip harness');
        $small = collect($pages)->firstWhere('page_type', 'BEST_FOR');
        $paw = $get('how to measure dog paws');
        $socks = $get('how to keep dog socks on');
        $leash = $get('how to choose a dog leash');
        $qualified = $relationship['actual']['decision'] === 'QUALIFIED';
        $mention = function ($source, $target) use ($pages, $previous) {
            $p = collect($pages)->firstWhere('page_id', $source);
            $r = collect($pages)->firstWhere('page_id', $target);
            $ctx = collect($previous['contexts'])->first(fn ($c) => $c['brief']['page_id'] === $source);

            return ($r['entity_a'] ?? null) !== null && (($p && in_array($r['entity_a'], [$p['entity_a'], $p['entity_b']], true)) || ($ctx && collect($ctx['brief']['table_rows'])->contains(fn ($row) => collect($row['cells'])->contains(fn ($c) => $c['product_id'] === $r['entity_a'] && $c['status'] === 'VERIFIED'))));
        };
        $guidePairs = array_map(fn ($p) => $p[0]['page_id'].'|'.$p[1]['page_id'], [[$a, $measure], [$b, $measure], [$a, $care], [$b, $care], [$cmp, $clips], [$cmp, $measure], [$small, $measure], [$measure, $cmp], [$clips, $cmp], [$paw, $socks], [$socks, $paw]]);
        $proposals = [];
        foreach ($oldEdges as $e) {
            $source = collect($nodes)->firstWhere('page_id', $e['from_page_id']);
            $target = collect($nodes)->firstWhere('page_id', $e['to_page_id']);
            if (! $source || ! $target) {
                throw new \RuntimeException('Old edge does not resolve');
            }
            $comparisonEdge = $source['page_type'] === 'PRODUCT_REVIEW' && $target['page_type'] === 'COMPARISON';
            $proposals[] = ['from_page_id' => $e['from_page_id'], 'to_page_id' => $e['to_page_id'], 'relationship_type' => $comparisonEdge ? 'COMPARISON' : $e['relationship_type'], 'reason' => $e['reason'], 'created_from' => ['Step6 LINK-EDGES#'.$e['from_page_id'].'→'.$e['to_page_id'], ...($comparisonEdge ? ['Step7 current qualified pair'] : [])], 'support' => ['declared_parent' => $target['parent_id'] === $source['page_id'], 'step6_edge' => true, 'qualified_pair' => $qualified, 'entity_mentioned' => $comparisonEdge ? in_array($source['entity_ids'][0], $target['entity_ids'], true) : $mention($source['page_id'], $target['page_id']), 'guide_responsibility' => in_array($source['page_id'].'|'.$target['page_id'], $guidePairs, true), 'distinct_adjacent_job' => $source['user_job'] !== $target['user_job'], 'category_context' => $source['parent_id'] === $target['parent_id']]];
        }
        $add = function ($from, $to, $type, $reason, $created, $support) use (&$proposals) {
            if (! collect($proposals)->contains(fn ($e) => $e['from_page_id'] === $from && $e['to_page_id'] === $to)) {
                $proposals[] = ['from_page_id' => $from, 'to_page_id' => $to, 'relationship_type' => $type, 'reason' => $reason, 'created_from' => $created, 'support' => $support];
            }
        };
        foreach ($pages as $p) {
            $add($p['page_id'], $p['parent_page_id'], 'PARENT', 'Orient within the actual existing topic hub; this is context, not a forced sibling/keyword recommendation', ['Step6 parent_page_id'], ['declared_parent' => collect($nodes)->contains(fn ($n) => $n['page_id'] === $p['parent_page_id'] && ! $n['candidate'])]);
        }
        foreach ([$a, $b, $cmp] as $p) {
            if ($methodology) {
                $add($p['page_id'], $methodology->id, 'METHODOLOGY', 'Understand how the sourced product facts and limited comparison conclusions were researched; one contextual reference only', ['P2.7 private methodology owner', 'Step8 source/method warnings'], ['methodology_context' => true]);
            }
        }
        $add($cmp['page_id'], $measure['page_id'], 'SUPPORTING_GUIDE', 'The exact two-variant choice requires actual dog measurements and scoped chart interpretation before choosing a size', ['Step8 verified comparison/interval inputs', 'Topic responsibility: general measurement'], ['guide_responsibility' => true, 'distinct_adjacent_job' => true]);
        foreach ([$a, $b] as $r) {
            $add($measure['page_id'], $r['page_id'], 'ENTITY_REFERENCE', 'Apply the general measurement explanation to the exact sourced variant and its own sizing limits, which the guide explicitly references', ['Step8 measurement table product mentions'], ['entity_mentioned' => $mention($measure['page_id'], $r['page_id'])]);
        }
        $add($care['page_id'], $b['page_id'], 'ENTITY_REFERENCE', 'Consult the exact Web Master source context for manufacturer care scope, rather than applying a generic wash instruction', ['Step8 care table explicit Web Master mention'], ['entity_mentioned' => $mention($care['page_id'], $b['page_id'])]);
        $alternative = collect($relationship['relationships'])->firstWhere('relationship_type', 'ALTERNATIVE');
        if ($alternative) {
            $add($a['page_id'], $b['page_id'], 'ALTERNATIVE', 'Proposed documented-handle substitute remains HOLD_DATA; no approved fit/handling or relationship review supports a recommendation', ['Step7 relationship '.$alternative['relationship_id']], ['entity_mentioned' => true, 'verified_alternative' => $alternative['status'] === 'VERIFIED']);
        }
        $edges = array_map(fn ($p) => $this->engine->evaluateEdge($p, $nodes, $asOf), $proposals);
        $this->policy->validateEdges($nodes, $edges);
        $selections = array_map(fn ($p) => $this->engine->selectLinks(collect($nodes)->firstWhere('page_id', $p['page_id']), $edges), $pages);
        $coverage = $this->engine->inboundCoverage($nodes, $edges);
        $text = json_decode(file_get_contents(database_path('schema/link-planning-text.json')), true, 512, JSON_THROW_ON_ERROR);
        $ownerRoles = [[$measure, [$a, $b, $cmp, $small]], [$clips, [$cmp]], [$a, [$measure, $cmp]], [$b, [$measure, $cmp]], [$cmp, [$a, $b]], [$care, [$a, $b]], [$paw, [$socks]], [$socks, [$paw]], [$leash, []]];
        $ownership = [];
        foreach ($ownerRoles as $i => [$owner, $support]) {
            $ownership[] = ['ownership_id' => 'owner10-'.($i + 1), 'topic' => $text['ownership'][$i]['topic'], 'canonical_explanation_owner' => $owner['page_id'], 'supporting_pages' => array_column($support, 'page_id'), 'summary_allowed_on_supporting_pages' => $text['ownership'][$i]['summary'], 'deep_copy_repetition_allowed' => false, 'status' => 'PLANNED_HELD_NOT_SEO_CANONICAL', 'created_from' => ['Step6 distinct user job', 'Step9 repetition/unique-value audit'], 'no_content_rewritten' => true];
        }
        $guideAudit = [];
        foreach (array_filter($pages, fn ($p) => $p['page_type'] === 'GUIDE') as $g) {
            $ctx = collect($previous['contexts'])->first(fn ($c) => $c['brief']['page_id'] === $g['page_id']);
            $guideAudit[] = ['page_id' => $g['page_id'], 'concept' => $g['guide_plan']['concept'] ?? null, 'source_supported_entities' => array_column($ctx['input']['verified_records'], 'product_id'), 'incoming_roles' => array_map(fn ($e) => ['source' => $e['from_page_id'], 'reason' => $e['reason']], array_values(array_filter($edges, fn ($e) => $e['to_page_id'] === $g['page_id'] && $e['context_strength'] === 'MEANINGFUL'))), 'next_decisions' => collect($selections)->firstWhere('page_id', $g['page_id']), 'commercial_node_links' => array_values(array_column(array_filter($edges, fn ($e) => $e['from_page_id'] === $g['page_id'] && in_array(collect($nodes)->firstWhere('page_id', $e['to_page_id'])['page_type'], ['PRODUCT_REVIEW', 'COMPARISON', 'BEST_FOR'], true)), 'to_page_id')), 'missing_graph_needs' => $g['product_family'] === 'DOG_HARNESS' ? ['Actual teaching-source review and target publication remain held'] : ['No verified commercial product/review set yet; do not invent nodes to fill a quota']];
        }
        $journeys = [];
        foreach (array_filter($pages, fn ($p) => $p['priority'] === 'P0') as $p) {
            $inbound = collect($coverage)->firstWhere('page_id', $p['page_id'])['meaningful_planned_inbound'];
            $next = array_values(array_filter($edges, fn ($e) => $e['from_page_id'] === $p['page_id'] && $e['context_strength'] === 'MEANINGFUL' && ! in_array($e['relationship_type'], ['PARENT', 'METHODOLOGY'], true)));
            $journeys[] = ['page_id' => $p['page_id'], 'arrives_from' => array_map(fn ($id) => collect($edges)->firstWhere('edge_id', $id)['from_page_id'], $inbound), 'current_question' => $p['primary_query'], 'user_job' => $p['user_job'], 'next_helpful' => array_map(fn ($e) => ['target' => $e['to_page_id'], 'anchor' => $e['suggested_anchor'], 'reason' => $e['reason']], $next), 'distracting_links' => $text['distractingLinks'], 'clear_next_decision' => count($next) > 0, 'publication_and_link_state' => 'HOLD; no active public candidate link'];
        }
        $cohortIds = ['site:home', 'hub:demo-dogs', $a['parent_page_id'], $a['page_id'], $b['page_id'], $cmp['page_id'], $measure['page_id']];
        $cohortKeys = array_map(fn ($pair) => $pair[0].'|'.$pair[1], [[$a['parent_page_id'], $a['page_id']], [$b['parent_page_id'], $b['page_id']], [$cmp['parent_page_id'], $cmp['page_id']], [$measure['parent_page_id'], $measure['page_id']], [$a['page_id'], $cmp['page_id']], [$b['page_id'], $cmp['page_id']], [$cmp['page_id'], $a['page_id']], [$cmp['page_id'], $b['page_id']], [$a['page_id'], $measure['page_id']], [$b['page_id'], $measure['page_id']], [$cmp['page_id'], $measure['page_id']], [$measure['page_id'], $cmp['page_id']]]);
        $cohortEdges = array_values(array_filter($edges, fn ($e) => in_array($e['from_page_id'].'|'.$e['to_page_id'], $cohortKeys, true) && $e['context_strength'] === 'MEANINGFUL'));
        $spine = array_map(fn ($s) => ['from_page_id' => $s[0], 'to_page_id' => $s[1], 'existing_live_link_observed' => collect($crawl['edges'])->contains(fn ($e) => $e['from'] === $s[2] && $e['to'] === $s[3]), 'sourcePath' => $s[2], 'targetPath' => $s[3], 'status' => 'EXISTING_CRAWL_EVIDENCE_NOT_NEW_ACTIVATION'], [['site:home', 'hub:demo-dogs', '/', '/dogs'], ['hub:demo-dogs', $a['parent_page_id'], '/dogs', '/dogs/harnesses']]);
        $cohort = ['nodes' => $cohortIds, 'edges' => [...$spine, ...$cohortEdges], 'status' => 'FUTURE_DEPENDENCY_COHORT_ONLY', 'candidate_pages' => 4, 'existing_ancestors' => 3, 'active' => false, 'publication_ready' => false, 'depth_target' => 'Existing home→Dogs→Harnesses spine, then contextual decision pages around depth 3; not all in main menu', 'gates' => $text['cohortGates']];
        $adapted = array_map(fn ($c) => $this->step9ContextAdapter($c, collect($selections)->firstWhere('page_id', $c['brief']['page_id'])), $previous['contexts']);
        $previews = array_map(fn ($c) => $this->renderer->render($c), $adapted);
        foreach ($previews as $i => $preview) {
            if ($preview['html'] !== $previous['previews'][$i]['html']) {
                throw new \RuntimeException('Step10 integration unexpectedly changes Step9 diagnostic content/links');
            }
        }
        $risk = $this->read($base.'step-9/DUPLICATION.json');
        $highIds = array_values(array_column(array_filter($risk, fn ($r) => $r['status'] === 'HIGH_REPETITION_RISK'), 'page_id'));
        $rolePlans = array_map(fn ($p) => ['page_id' => $p['page_id'], 'topic_ownership_ids' => array_values(array_column(array_filter($ownership, fn ($o) => $o['canonical_explanation_owner'] === $p['page_id'] || in_array($p['page_id'], $o['supporting_pages'], true)), 'ownership_id')), 'measured_repetition_resolved' => false, 'status' => 'STRUCTURAL_RESPONSIBILITY_PLAN_ONLY', 'reason' => 'Route reusable teaching to its owner while retaining exact model facts; original interpretation still required'], array_values(array_filter([$a, $b, $measure, $care, $clips], fn ($p) => in_array($p['page_id'], $highIds, true))));
        $summary = ['manifestCandidatesAnalyzed' => count($pages), 'p0JourneysAnalyzed' => count($journeys), 'contextualEdgesAssessed' => count($edges), 'plannedContextualEdges' => collect($edges)->where('render_state', 'PLANNED_PRIVATE')->count(), 'relationshipCounts' => array_count_values(array_column($edges, 'relationship_type')), 'renderStates' => array_count_values(array_column($edges, 'render_state')), 'meaningfulInbound' => collect($coverage)->where('classification', 'MEANINGFUL_INBOUND_PASS')->count(), 'weakInbound' => collect($coverage)->where('classification', 'WEAK_INBOUND')->count(), 'plannedOrphans' => collect($coverage)->where('classification', 'NO_INBOUND')->count(), 'currentLiveCandidateInbound' => collect($coverage)->filter(fn ($c) => $c['current_live_crawlable_inbound'] > 0)->count(), 'launchOrphanGateHeld' => collect($coverage)->filter(fn ($c) => $c['orphan_launch_gate'] !== 'PASS')->count(), 'publicLinksToPrivateCandidatesRendered' => 0, 'existingLocalBrokenLinks' => $crawl['counts']['broken_existing_links'], 'existingLocalRedirectLinks' => $crawl['counts']['redirecting_existing_links'], 'existingLocalDemoProductLinks' => $crawl['counts']['demo_product_target_links'], 'existingLocalLegacyDemoContentLinks' => $crawl['counts']['legacy_demo_content_links'], 'topicOwnershipRecords' => count($ownership), 'highRepetitionRoleSeparationPlans' => count($rolePlans), 'highRepetitionStillUnresolved' => count($highIds), 'repetitionMeasuredResolved' => 0, 'p0ClearNextDecision' => collect($journeys)->where('clear_next_decision', true)->count(), 'futureCohortNodes' => count($cohort['nodes']), 'futureCohortEdges' => count($cohort['edges']), 'remainingBlockerCategoriesForStep11' => 5, 'newPublicRoutes' => 0, 'newPublicLinks' => 0, 'newSitemapURLs' => 0, 'newArticleBodies' => 0, 'databaseWrites' => 0, 'runtimeAI' => false];

        return ['summary' => $summary, 'nodes' => $nodes, 'edges' => $edges, 'roleSeparationPlans' => $rolePlans, 'selections' => $selections, 'coverage' => $coverage, 'ownership' => $ownership, 'guideAudit' => $guideAudit, 'p0Journeys' => $journeys, 'cohort' => $cohort, 'crawl_scope' => $crawl['counts'], 'step4MergedOwners' => array_values(array_filter($this->read('docs/data-governance/2026-10-31/step-4/SAME-INTENT.json'), fn ($r) => $r['decision'] === 'MERGE')), 'previewContexts' => $adapted, 'previews' => $previews, 'as_of' => $asOf, 'source_step9_hash' => $run['result_hash']];
    }
}
