<?php

namespace Tests\Feature;

use App\Domain\Evidence\TruthPolicy;
use App\Domain\PilotGate\PilotService;
use Tests\TestCase;

class PilotServiceTest extends TestCase
{
    public function test_integrity_checked_pilot_archive_matches_source_and_remains_no_go(): void
    {
        $path = base_path('.runtime/pilot-source.json');
        if (! is_file($path)) {
            $this->markTestSkipped('Private pilot source fixture absent');
        }
        $fixture = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $actual = app(PilotService::class)->build($fixture['asOf']);
        foreach ($fixture['expected'] as $key => $value) {
            $this->assertSame(app(TruthPolicy::class)->canonical($value), app(TruthPolicy::class)->canonical($actual[$key]), $key);
        }
        $this->assertSame('NO_GO', $actual['decision']);
        $this->assertSame(0, $actual['PILOT_COHORT_SIZE']);
        $this->assertFalse($actual['public_actions_performed']);
    }
}
