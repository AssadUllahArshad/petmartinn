<?php

namespace Tests\Feature;

use App\Domain\Evidence\TruthPolicy;
use App\Domain\Release\ProjectionService;
use App\Domain\Release\ReleasePolicy;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class ReleaseProjectionTest extends TestCase
{
    use DatabaseTransactions;

    public function test_public_and_private_projection_match_source_and_preserve_fingerprint(): void
    {
        $path = base_path('.runtime/release-projection-source.json');
        if (! is_file($path)) {
            $this->markTestSkipped('Private release projection fixture absent');
        }
        $fixture = json_decode(file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
        foreach ([false => 'publicData', true => 'localData'] as $local => $key) {
            $actual = app(ProjectionService::class)->load((bool) $local);
            foreach ((array) $fixture->{$key} as $section => $expected) {
                $this->assertSame(hash('sha256', app(TruthPolicy::class)->canonical($expected)), hash('sha256', app(TruthPolicy::class)->canonical($actual[$section])), $key.'.'.$section);
            }
            if (! $local) {
                $this->assertSame($fixture->fingerprint, app(ProjectionService::class)->fingerprint(app(ReleasePolicy::class)->reference()['entries'][0], $actual, 'https://petsmartinn.com'));
            }
        }
    }
}
