<?php

namespace Tests\Feature;

use App\Domain\PagePlanning\PlanningPolicy;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PagePlanningTest extends TestCase
{
    public function test_source_eligibility_vectors_keep_unknown_and_independent_gates(): void
    {
        $vectors = json_decode(file_get_contents(base_path('tests/Fixtures/page-planning-vectors.json')), false, 512, JSON_THROW_ON_ERROR);
        foreach ($vectors as $v) {
            $this->assertSame(json_encode($v->expected), json_encode(app(PlanningPolicy::class)->pageEligibility($v->input)));
        }
    }

    public function test_preserved_candidates_graph_and_formula_safe_csv_match_source(): void
    {
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/page-planning-candidates.json')), false, 512, JSON_THROW_ON_ERROR);
        $policy = app(PlanningPolicy::class);
        foreach ($fixture->pages as $page) {
            $parsed = $policy->candidate($page);
            $this->assertSame('HOLD_DATA', $parsed['status']);
            $this->assertFalse($parsed['public_route_created']);
            $this->assertFalse($parsed['quality_gate_state']->eligible_for_brief);
        }
        $this->assertSame(['candidates' => 10, 'edges' => 25, 'orphans' => 0], $policy->validateGraph($fixture->pages, $fixture->edges, $fixture->hubs));
        $this->assertSame(file_get_contents(base_path('tests/Fixtures/page-planning-source.csv')), $policy->csvManifest($fixture->pages));
        $this->assertStringContainsString('"\'=formula"', $policy->csvManifest([(object) ['title' => '=formula']]));
    }

    public function test_candidate_contract_rejects_false_readiness_ownership_and_exact_entity_claims(): void
    {
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/page-planning-candidates.json')), false, 512, JSON_THROW_ON_ERROR);
        foreach (['published', 'ready', 'owner', 'pair', 'slug'] as $invalid) {
            $page = json_decode(json_encode($fixture->pages[$invalid === 'pair' ? 2 : 0]));
            if ($invalid === 'published') {
                $page->status = 'PUBLISHED';
            }if ($invalid === 'ready') {
                $page->status = 'READY_FOR_BRIEF';
            }if ($invalid === 'owner') {
                $page->canonical_owner = 'other';
            }if ($invalid === 'pair') {
                $page->entity_b = $page->entity_a;
            }if ($invalid === 'slug') {
                $page->provisional_slug = '/reviews/fake?rating=5';
            }
            try {
                app(PlanningPolicy::class)->candidate($page);
                $this->fail('Invalid candidate accepted: '.$invalid);
            } catch (ValidationException|\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_planning_rejects_duplicate_ownership_dangling_and_live_edges(): void
    {
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/page-planning-candidates.json')), false, 512, JSON_THROW_ON_ERROR);
        foreach (['duplicate', 'dangling', 'live'] as $invalid) {
            $pages = json_decode(json_encode($fixture->pages));
            $edges = json_decode(json_encode($fixture->edges));
            if ($invalid === 'duplicate') {
                $pages[] = $pages[0];
            }if ($invalid === 'dangling') {
                $edges[0]->to_page_id = 'missing';
            }if ($invalid === 'live') {
                $edges[0]->status = 'LIVE';
            }
            try {
                app(PlanningPolicy::class)->validateGraph($pages, $edges, $fixture->hubs);
                $this->fail('Invalid graph accepted: '.$invalid);
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }
}
