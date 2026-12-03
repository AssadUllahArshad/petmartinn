<?php

namespace Tests\Feature;

use App\Domain\EvidenceIntake\IntakeStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class EvidenceStoreTest extends TestCase
{
    private array $directories = [];

    private function fixture(): array
    {
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/evidence-intake-vectors.json')), false, 512, JSON_THROW_ON_ERROR);
        $this->travelTo(CarbonImmutable::parse($fixture->now));
        $root = sys_get_temp_dir().'/petsmartinn-evidence-'.bin2hex(random_bytes(8));
        mkdir($root, 0700);
        $this->directories[] = $root;
        mkdir($root.'/originals', 0700);
        file_put_contents($root.'/originals/record.txt', 'TEST ONLY evidence');
        $submission = $fixture->rows[0]->args[0];
        $submission->supporting_files[0]->sha256 = hash_file('sha256', $root.'/originals/record.txt');
        $approved = collect($fixture->rows)->first(fn ($v) => $v->function === 'assessEvidence' && ! $v->error && data_get($v, 'expected.record.verification_status') === 'APPROVED_FOR_USE');
        $review = (array) $approved->args[2];
        $review['reviewer'] = (array) $review['reviewer'];

        return [$root, $submission, (array) $approved->args[1], $review];
    }

    protected function tearDown(): void
    {
        foreach ($this->directories as $root) {
            if (str_starts_with($root, sys_get_temp_dir().'/petsmartinn-evidence-')) {
                File::deleteDirectory($root);
            }
        }
        parent::tearDown();
    }

    public function test_receipt_and_review_are_private_append_only_and_never_authorize_publication(): void
    {
        [$root,$submission,$action,$review] = $this->fixture();
        $store = new IntakeStore($root.'/ledger', $root.'/originals');
        $receipt = $store->receive($submission, $submission->submitted_at);
        $this->assertSame('RECEIVED', $receipt['verification_status']);
        $this->assertFalse($receipt['submitter_role_verified']);
        $this->assertSame(0600, fileperms($root.'/ledger/00000001.json') & 0777);
        $result = $store->review($submission->intake_id, $action, $review, [$action], true);
        $this->assertSame('RESOLVED', $result['effect']['new_state']);
        $this->assertFalse($result['effect']['publication_authorized']);
        $this->assertCount(2, $store->history());
        $this->assertSame('TEST ONLY evidence', file_get_contents($root.'/originals/record.txt'));
        try {
            $store->receive($submission, $submission->submitted_at);
            $this->fail('Duplicate accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Duplicate intake ID', $e->getMessage());
        }
        try {
            $store->review($submission->intake_id, $action, $review, [$action], true);
            $this->fail('Review overwritten');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringStartsWith('Review is immutable', $e->getMessage());
        }
        $this->assertCount(2, $store->history());
    }

    public function test_modified_originals_cannot_be_reviewed(): void
    {
        [$root,$submission,$action,$review] = $this->fixture();
        $store = new IntakeStore($root.'/ledger', $root.'/originals');
        $store->receive($submission, $submission->submitted_at);
        file_put_contents($root.'/originals/record.txt', 'Changed evidence');
        try {
            $store->review($submission->intake_id, $action, $review, [$action], true);
            $this->fail('Changed evidence accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Evidence changed / checksum mismatch', $e->getMessage());
        }
        $this->assertCount(1, $store->history());
    }

    public function test_tampered_audit_chain_is_rejected(): void
    {
        [$root,$submission] = $this->fixture();
        $store = new IntakeStore($root.'/ledger', $root.'/originals');
        $store->receive($submission, $submission->submitted_at);
        $path = $root.'/ledger/00000001.json';
        $row = json_decode(file_get_contents($path));
        $row->event->record->verification_status = 'APPROVED_FOR_USE';
        file_put_contents($path, json_encode($row));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Audit integrity failure');
        $store->history();
    }

    public function test_traversal_env_and_symlink_evidence_are_rejected_without_events(): void
    {
        [$root,$submission] = $this->fixture();
        file_put_contents($root.'/outside.txt', 'outside');
        file_put_contents($root.'/originals/.env', 'private');
        symlink($root.'/outside.txt', $root.'/originals/link.txt');
        $store = new IntakeStore($root.'/ledger', $root.'/originals');
        foreach (['../outside.txt', '.env', 'link.txt'] as $name) {
            $submission->supporting_files[0]->reference = $name;
            $submission->supporting_files[0]->sha256 = hash('sha256', 'outside');
            try {
                $store->receive($submission, $submission->submitted_at);
                $this->fail('Unsafe evidence accepted');
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('Unsafe evidence reference', $e->getMessage());
            }
        }
        $this->assertSame([], $store->history());
    }

    public function test_repository_store_is_rejected_before_any_directory_is_created(): void
    {
        [$root] = $this->fixture();
        $path = base_path('.runtime/forbidden-intake-'.bin2hex(random_bytes(4)));
        try {
            new IntakeStore($path, $root.'/originals');
            $this->fail('Repository store accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('outside repository', $e->getMessage());
        }
        $this->assertDirectoryDoesNotExist($path);
    }

    public function test_source_generated_audit_history_hashes_remain_compatible(): void
    {
        [$root] = $this->fixture();
        $store = new IntakeStore($root.'/ledger', $root.'/originals');
        $files = json_decode(file_get_contents(base_path('tests/Fixtures/evidence-source-history.json')), true, 512, JSON_THROW_ON_ERROR);
        foreach ($files as $file) {
            file_put_contents($root.'/ledger/'.$file['name'], $file['raw']);
        }
        $rows = $store->history();
        $this->assertCount(2, $rows);
        $this->assertSame('RECEIVED', $rows[0]->event->kind);
        $this->assertSame('REVIEWED', $rows[1]->event->kind);
    }

    public function test_only_local_mode_defers_production_dependency_without_publishing(): void
    {
        [$root,$submission,$action,$review] = $this->fixture();
        $action['dependencies'] = ['production-library'];
        $production = [...$action, 'action_id' => 'production-library', 'dependencies' => []];
        foreach (['LOCAL_DEVELOPMENT_COMPLETION' => 'RESOLVED', 'DEPLOYMENT_PREPARATION' => 'OPEN'] as $mode => $expected) {
            $store = new IntakeStore($root.'/'.$mode, $root.'/originals', $mode);
            $store->receive($submission, $submission->submitted_at);
            $result = $store->review($submission->intake_id, $action, $review, [$action, $production], true);
            $this->assertSame($expected, $result['effect']['new_state']);
            $this->assertFalse($result['effect']['publication_authorized']);
        }
    }

    public function test_only_reviewed_json_exports_create_read_only_reconciliation_snapshots(): void
    {
        [$root] = $this->fixture();
        $vectors = json_decode(file_get_contents(base_path('tests/Fixtures/evidence-intake-vectors.json')));
        $v = collect($vectors->rows)->first(fn ($v) => $v->function === 'assessEvidence' && data_get($v, 'args.0.evidence_type') === 'PRODUCTION_EXPORT');
        $submission = (object) (array) $v->args[0];
        foreach (['received_at', 'verification_status', 'reviewed_by', 'reviewed_at', 'submitter_role_verified'] as $key) {
            unset($submission->{$key});
        }
        $raw = json_encode((object) ['environment' => 'TEST ONLY', 'exported_at' => '2026-11-01T00:00:00.000Z', 'authorization_reference' => 'TEST ONLY', 'completeness' => (object) ['content' => false], 'records' => [], 'inventories' => (object) ['content' => []]]);
        file_put_contents($root.'/originals/export.json', $raw);
        $submission->supporting_files = [(object) ['reference' => 'export.json', 'sha256' => hash('sha256', $raw), 'format' => 'JSON']];
        $action = (array) $v->args[1];
        $review = (array) $v->args[2];
        $review['reviewer'] = (array) $review['reviewer'];
        $store = new IntakeStore($root.'/ledger', $root.'/originals');
        $store->receive($submission, $submission->submitted_at);
        try {
            $store->reconcileExport($submission->intake_id, []);
            $this->fail('Unreviewed export accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Reviewed export required', $e->getMessage());
        }
        $result = $store->review($submission->intake_id, $action, $review, [$action], true);
        $this->assertSame('OPEN', $result['effect']['new_state']);
        $snapshot = $store->reconcileExport($submission->intake_id, []);
        $this->assertFalse($snapshot['operational_mutations']);
        $this->assertFalse($snapshot['reconciliation_completed']);
        $this->assertSame($raw, file_get_contents($root.'/originals/export.json'));
        $this->assertCount(3, $store->history());
    }

    public function test_existing_lock_is_not_overwritten_or_bypassed(): void
    {
        [$root,$submission] = $this->fixture();
        $store = new IntakeStore($root.'/ledger', $root.'/originals');
        file_put_contents($root.'/ledger/.lock', 'existing owner');
        try {
            $store->receive($submission, $submission->submitted_at);
            $this->fail('Store lock bypassed');
        } catch (\RuntimeException $e) {
            $this->assertSame('Evidence store is locked', $e->getMessage());
        }
        $this->assertSame('existing owner', file_get_contents($root.'/ledger/.lock'));
        $this->assertSame([], $store->history());
    }
}
