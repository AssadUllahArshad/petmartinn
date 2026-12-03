<?php

namespace Tests\Feature;

use App\Domain\Suitability\DecisionService;
use App\Models\AdminUser;
use App\Models\AuditLog;
use App\Models\EditorialRecord;
use App\Models\Product;
use App\Models\UseCaseEvaluation;
use App\Models\UseCaseMethod;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SuitabilityWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    private function request(array $input): TestResponse
    {
        $parts = parse_url(config('app.url'));
        $origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');

        return $this->withHeader('Origin', $origin)->postJson('/api/admin/suitability', $input);
    }

    public function test_all_six_preserved_historical_evaluations_replay_without_rewriting_them(): void
    {
        $this->actingAs(AdminUser::factory()->create());
        $rows = UseCaseEvaluation::orderBy('id')->get();
        $this->assertCount(6, $rows);
        $before = $rows->toJson();

        foreach ($rows as $row) {
            $replay = app(DecisionService::class)->replay($row->id);
            $this->assertSame('REPRODUCIBLE', $replay['status'], $row->id);
            $this->assertTrue($replay['historical_only']);
            $this->assertFalse($replay['current_recommendation']);
        }

        $this->assertSame($before, UseCaseEvaluation::orderBy('id')->get()->toJson());
    }

    public function test_snapshot_is_server_derived_append_only_and_unknown_facts_are_not_scored(): void
    {
        $this->actingAs(AdminUser::factory()->create());
        $p = Product::factory()->create();
        $method = UseCaseMethod::orderBy('id')->firstOrFail();
        $before = UseCaseEvaluation::count();

        $response = $this->request(['action' => 'SAVE_EVALUATION', 'method_id' => $method->id, 'product_id' => $p->id, 'subject' => (object) []])->assertOk()->assertJsonPath('score', null);

        $row = UseCaseEvaluation::findOrFail($response->json('evaluation_id'));
        $this->assertSame($before + 1, UseCaseEvaluation::count());
        $this->assertSame('INSUFFICIENT_DATA', $row->eligibilityStatus);
        $this->assertTrue($row->manualReviewRequired);
        $this->assertSame($p->id, $row->inputSnapshot->product->product_id);
        $this->assertTrue(AuditLog::where('entityId', $row->id)->where('action', 'decision-evaluation-recorded')->exists());
        $this->assertSame('REPRODUCIBLE', app(DecisionService::class)->replay($row->id)['status']);
        $this->get('/admin/suitability/replay/'.$row->id)->assertOk()->assertSee('not a current recommendation');
    }

    public function test_actual_owner_review_is_audited_and_does_not_enable_scores_or_change_definitions(): void
    {
        $owner = AdminUser::factory()->owner()->create();
        $this->actingAs($owner);
        $method = UseCaseMethod::orderBy('id')->firstOrFail();
        $before = $method->definitionHash;

        $r = $this->request(['action' => 'REVIEW_METHOD', 'method_id' => $method->id, 'decision' => 'APPROVE', 'reason' => 'Reviewed the declared evidence constraints and limitations.'])->assertOk();

        $this->assertSame($before, $method->fresh()->definitionHash);
        $this->assertFalse($method->fresh()->definition->scoring_enabled);
        $review = EditorialRecord::findOrFail($r->json('review_id'));
        $this->assertSame($owner->id, $review->data->reviewer_id);
        $this->assertTrue(app(DecisionService::class)->approval($method->id, $before)['approved']);
        $this->actingAs(AdminUser::factory()->create());
        $this->request(['action' => 'REVIEW_METHOD', 'method_id' => $method->id, 'decision' => 'REJECT', 'reason' => 'Attempted editor review is forbidden.'])->assertForbidden();
    }

    public function test_forged_scores_subjects_origins_and_demo_candidates_are_rejected_without_new_snapshots(): void
    {
        $this->actingAs(AdminUser::factory()->create());
        $p = Product::factory()->create();
        $method = UseCaseMethod::orderBy('id')->firstOrFail();
        $before = UseCaseEvaluation::count();
        $payload = ['action' => 'SAVE_EVALUATION', 'method_id' => $method->id, 'product_id' => $p->id, 'subject' => (object) []];

        $this->postJson('/api/admin/suitability', $payload)->assertForbidden();
        $this->request([...$payload, 'score' => 100])->assertStatus(400);
        $this->request([...$payload, 'subject' => (object) ['breed' => 'pug']])->assertStatus(400);
        $this->request([...$payload, 'subject' => []])->assertStatus(400);
        $p->forceFill(['isDemo' => true])->save();
        $this->request($payload)->assertStatus(400);

        $this->assertSame($before, UseCaseEvaluation::count());
    }

    public function test_private_workbench_renders_existing_methods_and_invalid_selection_is_visible(): void
    {
        $this->get('/admin/suitability')->assertRedirect('/admin/login');
        $this->actingAs(AdminUser::factory()->create());

        $this->get('/admin/suitability')->assertOk()->assertSee('Private suitability decisions')->assertSee('Immutable evaluation history')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get('/admin/suitability?method=not-a-method')->assertOk()->assertSee('Unknown method selection');
        $this->get('/admin/suitability?girth=oops')->assertOk()->assertSee('Enter a positive measured girth');
    }

    public function test_existing_method_version_cannot_be_replaced(): void
    {
        $this->actingAs(AdminUser::factory()->owner()->create());
        $method = UseCaseMethod::orderBy('id')->firstOrFail();
        $definition = json_decode(json_encode($method->definition), true);
        $definition['name'] = 'An altered immutable definition';

        $this->expectException(ValidationException::class);
        app(DecisionService::class)->register($definition);
    }

    public function test_all_source_canonical_decision_inputs_match(): void
    {
        $path = base_path('.runtime/suitability-products.json');
        if (! is_file($path)) {
            $this->markTestSkipped('Private source decision input fixture absent');
        }
        $fixture = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $this->travelTo(CarbonImmutable::parse($fixture['asOf']));
        foreach ($fixture['rows'] as $expected) {
            $actual = app(DecisionService::class)->decisionProduct($expected['product_id']);
            $this->assertSame(json_encode($expected), json_encode($actual), $expected['product_id']);
        }
    }
}
