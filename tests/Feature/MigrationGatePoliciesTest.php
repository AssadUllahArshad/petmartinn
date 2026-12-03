<?php

namespace Tests\Feature;

use App\Domain\BlockerRepair\RepairPolicy;
use App\Domain\Evidence\TruthPolicy;
use App\Domain\InternalLinks\LinkEngine;
use App\Domain\InternalLinks\LinkPolicy;
use App\Domain\PilotGate\LaunchPolicy;
use App\Domain\PreindexQa\QaPolicy;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class MigrationGatePoliciesTest extends TestCase
{
    public function test_source_link_qa_pilot_and_research_repair_policy_vectors_match(): void
    {
        $vectors = json_decode(file_get_contents(base_path('tests/Fixtures/migration-gate-vectors.json')), true, 512, JSON_THROW_ON_ERROR);
        $classes = ['links' => LinkPolicy::class, 'linkEngine' => LinkEngine::class, 'qa' => QaPolicy::class, 'pilot' => LaunchPolicy::class, 'repair' => RepairPolicy::class];
        foreach ($vectors as $index => $v) {
            try {
                $result = app($classes[$v['group']])->{$v['function']}(...$v['args']);
                $this->assertFalse($v['error'], 'Expected rejection '.$index);
                $this->assertSame(app(TruthPolicy::class)->canonical($v['expected']), app(TruthPolicy::class)->canonical($result), $index.' '.$v['group'].'.'.$v['function']);
            } catch (\InvalidArgumentException|ValidationException $exception) {
                $this->assertTrue($v['error'], $index.' '.$exception->getMessage());
            }
        }
    }
}
