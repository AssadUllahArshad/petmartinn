<?php

namespace Tests\Feature;

use App\Domain\EvidenceIntake\IntakePolicy;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class EvidenceIntakeTest extends TestCase
{
    public function test_source_receipt_scope_role_evidence_reentry_and_reconciliation_vectors_match(): void
    {
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/evidence-intake-vectors.json')), false, 512, JSON_THROW_ON_ERROR);
        $this->travelTo(CarbonImmutable::parse($fixture->now));
        foreach ($fixture->rows as $v) {
            $args = $v->args;
            if (in_array($v->function, ['assessEvidence', 'actionEffect', 'intakeReentry'], true)) {
                $args = array_map(fn ($a) => is_object($a) ? (array) $a : $a, $args);
                if ($v->function === 'assessEvidence') {
                    $args[2]['reviewer'] = (array) $args[2]['reviewer'];
                }
                if ($v->function === 'actionEffect') {
                    $args[0]['record'] = (array) $args[0]['record'];
                }
            }
            if ($v->function === 'detectConflicts') {
                $args = array_map(fn ($a) => array_map(fn ($row) => (array) $row, $a), $args);
            }
            if ($v->function === 'reconciliationSnapshot') {
                $args[1] = array_map(fn ($row) => (array) $row, $args[1]);
            }
            try {
                $result = app(IntakePolicy::class)->{$v->function}(...$args);
                $this->assertFalse($v->error, 'Expected rejection: '.$v->function);
                $this->assertSame(json_encode($v->expected), json_encode($result), $v->function);
            } catch (ValidationException|\InvalidArgumentException $e) {
                $this->assertTrue($v->error, $v->function.': '.$e->getMessage());
            }
        }
    }
}
