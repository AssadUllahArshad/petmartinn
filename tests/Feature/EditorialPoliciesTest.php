<?php

namespace Tests\Feature;

use App\Domain\Editorial\CompletionPolicy;
use App\Domain\Evidence\TruthPolicy;
use App\Domain\Frontend\DiscoveryPolicy;
use App\Domain\Frontend\HomePolicy;
use App\Domain\Frontend\MediaPolicy;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class EditorialPoliciesTest extends TestCase
{
    public function test_source_editorial_readiness_discovery_media_and_home_policies_match(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-28T12:00:00.000Z'));
        $vectors = json_decode(file_get_contents(base_path('tests/Fixtures/editorial-policy-vectors.json')), true, 512, JSON_THROW_ON_ERROR);
        $classes = ['discovery' => DiscoveryPolicy::class, 'media' => MediaPolicy::class, 'home' => HomePolicy::class];
        foreach ($vectors as $index => $v) {
            try {
                $actual = app($classes[$v['group']] ?? CompletionPolicy::class)->{$v['function']}(...$v['args']);
                $this->assertFalse($v['error'], 'Expected rejection '.$index);
                $this->assertSame(app(TruthPolicy::class)->canonical($v['expected']), app(TruthPolicy::class)->canonical($actual), $index.' '.$v['function']);
            } catch (\InvalidArgumentException $exception) {
                $this->assertTrue($v['error'], $index.' '.$exception->getMessage());
            }
        }
    }
}
