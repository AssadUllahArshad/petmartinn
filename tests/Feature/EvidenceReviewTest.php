<?php

namespace Tests\Feature;

use App\Domain\EvidenceIntake\IntakePolicy;
use App\Domain\EvidenceIntake\IntakeService;
use App\Models\AdminUser;
use App\Models\AffiliateClick;
use App\Models\Product;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class EvidenceReviewTest extends TestCase
{
    use DatabaseTransactions;

    private array $directories = [];

    protected function tearDown(): void
    {
        foreach ($this->directories as $root) {
            if (str_starts_with($root, sys_get_temp_dir().'/petsmartinn-review-')) {
                File::deleteDirectory($root);
            }
        }
        parent::tearDown();
    }

    private function fixture(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-28T12:00:00.000Z'));
        $root = sys_get_temp_dir().'/petsmartinn-review-'.bin2hex(random_bytes(8));
        mkdir($root, 0700);
        mkdir($root.'/originals', 0700);
        $this->directories[] = $root;
        file_put_contents($root.'/originals/record.txt', 'TEST ONLY evidence');
        config(['evidence.store' => $root.'/ledger', 'evidence.originals' => $root.'/originals', 'evidence.approved_merchant_hosts' => '["example.com"]']);
        $service = app(IntakeService::class);
        $product = 'harness-20261030-front-range-30503-355m';
        $context = $service->context('destination-'.$product, [$product]);
        $v = json_decode(file_get_contents(base_path('tests/Fixtures/evidence-intake-vectors.json')));
        $submission = $v->rows[0]->args[0];
        $submission->intake_id = 'TEST_AUTHENTICATED_INTAKE';
        $submission->action_id = $context['action']['action_id'];
        $submission->candidate_ids = $context['action']['candidate_ids'];
        $submission->scope->action_id = $submission->action_id;
        $submission->scope->candidate_ids = $submission->candidate_ids;
        $submission->scope->product_ids = [$product];
        $submission->related_product_ids = [$product];
        $submission->details->product_id = $product;
        $submission->details->go_product_id = $product;
        $submission->scope->artifact_sha256 = $context['artifact_sha256'];
        $submission->supporting_files[0]->sha256 = hash_file('sha256', $root.'/originals/record.txt');
        $service->store()->receive($submission);

        return [$service, $submission, ['action_id' => $submission->action_id, 'reason' => 'Synthetic authenticated review only; no actual product approval.', 'submitter_identity_verified' => true, 'outcome' => 'APPROVED_FOR_USE', 'conflicts' => [], 'all_requirements_verified' => true], $root];
    }

    public function test_evidence_context_hashes_match_preserved_source_snapshots(): void
    {
        $path = base_path('.runtime/evidence-context-source.json');
        if (! is_file($path)) {
            $this->markTestSkipped('Private source context fixture absent');
        }$fixture = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $this->travelTo(CarbonImmutable::parse($fixture['asOf']));
        foreach ($fixture['rows'] as $row) {
            $actual = app(IntakeService::class)->context($row['actionId'], $row['products']);
            $this->assertSame($row['expected']['artifact_sha256'], $actual['artifact_sha256'], $row['actionId']);
        }
    }

    public function test_review_uses_actual_owner_and_never_updates_affiliate_destinations_or_historical_clicks(): void
    {
        [$service,$submission,$input] = $this->fixture();
        $owner = AdminUser::factory()->owner()->create();
        $this->actingAs($owner);
        $p = Product::findOrFail($submission->related_product_ids[0]);
        $before = $p->toJson();
        $clicks = AffiliateClick::count();
        $result = $service->review($submission->intake_id, $input);
        $this->assertSame('APPROVED_FOR_USE', $result['result']['record']['verification_status']);
        $this->assertSame($owner->id, $result['result']['record']['reviewed_by']);
        $this->assertFalse($result['effect']['publication_authorized']);
        $this->assertSame($before, $p->fresh()->toJson());
        $this->assertSame($clicks, AffiliateClick::count());
        $this->assertCount(2, $service->store()->history());
    }

    public function test_forged_reviewer_and_editor_owner_approval_are_rejected_without_ledger_event(): void
    {
        [$service,$submission,$input] = $this->fixture();
        $this->actingAs(AdminUser::factory()->create());
        try {
            $service->review($submission->intake_id, [...$input, 'reviewer' => ['id' => 'fake', 'role' => 'OWNER']]);
            $this->fail('Forged reviewer accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Unexpected evidence review fields', $e->getMessage());
        }
        try {
            $service->review($submission->intake_id, $input);
            $this->fail('Editor approved owner-only evidence');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Authenticated reviewer role mismatch', $e->getMessage());
        }
        $this->assertCount(1, $service->store()->history());
    }

    public function test_changed_canonical_product_context_marks_receipt_scope_mismatch(): void
    {
        [$service,$submission,$input] = $this->fixture();
        $this->actingAs(AdminUser::factory()->owner()->create());
        $p = Product::findOrFail($submission->related_product_ids[0]);
        $p->forceFill(['ourTake' => 'Synthetic changed editorial judgment'])->save();
        $result = $service->review($submission->intake_id, $input);
        $this->assertSame('SCOPE_MISMATCH', $result['result']['record']['verification_status']);
        $this->assertFalse($result['effect']['publication_authorized']);
        $this->assertNotSame('RESOLVED', $result['effect']['new_state']);
    }

    public function test_private_api_checks_origin_and_persisted_reviewer(): void
    {
        [$service,$submission,$input] = $this->fixture();
        $this->actingAs(AdminUser::factory()->owner()->create());
        $path = '/api/admin/evidence-intake/'.$submission->intake_id.'/review';
        $this->postJson($path, $input)->assertForbidden();
        $parts = parse_url(config('app.url'));
        $origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        $this->withHeader('Origin', $origin)->postJson($path, $input)->assertOk()->assertJsonPath('verification_status', 'APPROVED_FOR_USE')->assertJsonPath('publication_authorized', false);
    }

    public function test_cli_receives_metadata_as_unverified_and_checks_history_without_exposing_contents(): void
    {
        [$service,$submission,$input,$root] = $this->fixture();
        $submission->intake_id = 'TEST_CLI_INTAKE';
        file_put_contents($root.'/metadata.json', app(IntakePolicy::class)->json($submission));
        $this->artisan('research:evidence', ['operation' => 'receive', '--input' => $root.'/metadata.json'])->expectsOutputToContain('"verification_status":"RECEIVED"')->assertSuccessful();
        $this->artisan('research:evidence', ['operation' => 'history'])->expectsOutputToContain('"events":2')->assertSuccessful();
        $this->assertCount(2, $service->store()->history());
    }
}
