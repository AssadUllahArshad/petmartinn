<?php

namespace Tests\Feature;

use App\Domain\Evidence\TruthPolicy;
use App\Domain\Release\MetadataPolicy;
use App\Domain\Release\ReleasePolicy;
use Tests\TestCase;

class ReleasePoliciesTest extends TestCase
{
    public function test_source_preview_registry_approval_and_metadata_vectors_match(): void
    {
        $vectors = json_decode(file_get_contents(base_path('tests/Fixtures/release-policy-vectors.json')), true, 512, JSON_THROW_ON_ERROR);
        foreach ($vectors as $index => $v) {
            try {
                $class = $v['group'] === 'metadata' ? MetadataPolicy::class : ReleasePolicy::class;
                $actual = app($class)->{$v['function']}(...$v['args']);
                $this->assertFalse($v['error'], 'Expected rejection '.$index);
                $this->assertSame(app(TruthPolicy::class)->canonical($v['expected']), app(TruthPolicy::class)->canonical($actual), $index.' '.$v['function']);
            } catch (\InvalidArgumentException $exception) {
                $this->assertTrue($v['error'], $index.' '.$exception->getMessage());
            }
        }
    }

    public function test_release_configuration_requires_literal_lowercase_true(): void
    {
        $keys = ['PUBLIC_RELEASE_ENABLED', 'PUBLIC_INDEX_ENABLED', 'PUBLIC_SITEMAP_ENABLED'];
        $before = [];
        foreach ($keys as $key) {
            $before[$key] = [array_key_exists($key, $_ENV), $_ENV[$key] ?? null];
        }
        try {
            foreach (['true', 'TRUE', '1', 'false', ''] as $value) {
                foreach ($keys as $key) {
                    $_ENV[$key] = $value;
                }
                $config = require config_path('release.php');
                foreach ($keys as $key) {
                    $this->assertSame($value === 'true' ? 'true' : 'false', $config[$key]);
                }
            }
        } finally {
            foreach ($keys as $key) {
                if ($before[$key][0]) {
                    $_ENV[$key] = $before[$key][1];
                } else {
                    unset($_ENV[$key]);
                }
            }
        }
    }
}
