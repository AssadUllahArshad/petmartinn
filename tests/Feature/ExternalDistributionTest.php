<?php

namespace Tests\Feature;

use App\Domain\Evidence\TruthPolicy;
use App\Domain\ExternalDistribution\DistributionPolicy;
use App\Domain\ExternalDistribution\ReferralPolicy;
use App\Domain\ExternalDistribution\RegistryValidator;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ExternalDistributionTest extends TestCase
{
    public function test_source_private_distribution_qualification_registry_and_referral_replay_vectors_match(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-28T12:00:00.000Z'));
        $vectors = json_decode(file_get_contents(base_path('tests/Fixtures/external-distribution-vectors.json')), true, 512, JSON_THROW_ON_ERROR);
        foreach ($vectors as $index => $v) {
            $class = $v['group'] === 'referral' ? ReferralPolicy::class : (str_starts_with($v['function'], 'validate') ? RegistryValidator::class : DistributionPolicy::class);
            try {
                $actual = app($class)->{$v['function']}(...$v['args']);
                $this->assertFalse($v['error'], 'Expected rejection '.$index);
                $this->assertSame(hash('sha256', app(TruthPolicy::class)->canonical($v['expected'])), hash('sha256', app(TruthPolicy::class)->canonical($actual)), $index.' '.$v['function']);
            } catch (\InvalidArgumentException|ValidationException $exception) {
                $this->assertTrue($v['error'], $index.' '.$v['function'].' '.$exception->getMessage());
            }
        }
    }
}
