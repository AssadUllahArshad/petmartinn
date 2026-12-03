<?php

namespace Tests\Feature;

use App\Domain\Seo\QueryPolicy;
use Tests\TestCase;

class QueryPolicyTest extends TestCase
{
    public function test_every_source_query_vector_has_the_same_status_redirect_and_canonical(): void
    {
        $vectors = json_decode(file_get_contents(base_path('tests/Fixtures/query-policy.json')), true, 512, JSON_THROW_ON_ERROR);
        foreach ($vectors as $i => $v) {
            $actual = app(QueryPolicy::class)->state($v['path'], $v['raw'], $v['kind'], $v['total']);
            $this->assertSame($v['expected'], $actual, 'Source query vector '.$i);
        }
    }
}
