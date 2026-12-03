<?php

namespace Tests\Feature;

use App\Domain\Evidence\TruthPolicy;
use App\Domain\SchemaAffiliate\LinkQualification;
use App\Domain\SchemaAffiliate\SchemaPolicy;
use App\Domain\Seo\UrlPolicy;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class UrlSchemaPolicyTest extends TestCase
{
    public function test_source_url_schema_and_paid_link_policy_vectors_match(): void
    {
        $vectors = json_decode(file_get_contents(base_path('tests/Fixtures/url-schema-policy-vectors.json')), true, 512, JSON_THROW_ON_ERROR);
        $classes = ['url' => UrlPolicy::class, 'schema' => SchemaPolicy::class, 'link' => LinkQualification::class];
        foreach ($vectors as $index => $v) {
            try {
                $actual = app($classes[$v['group']])->{$v['function']}(...$v['args']);
                $this->assertFalse($v['error'], 'Expected rejection '.$index);
                $this->assertSame(app(TruthPolicy::class)->canonical($v['expected']), app(TruthPolicy::class)->canonical($actual), $index.' '.$v['function']);
            } catch (\InvalidArgumentException|ValidationException $exception) {
                $this->assertTrue($v['error'], $index.' '.$exception->getMessage());
            }
        }
    }
}
