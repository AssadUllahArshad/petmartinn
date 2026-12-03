<?php

namespace Tests\Feature;

use App\Domain\ProductRelationships\PairEngine;
use App\Domain\ProductRelationships\RelationshipPolicy;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ProductRelationshipsTest extends TestCase
{
    public function test_source_pair_relationship_alternative_and_sparse_graph_contracts_match(): void
    {
        $vectors = json_decode(file_get_contents(base_path('tests/Fixtures/product-relationship-vectors.json')), true, 512, JSON_THROW_ON_ERROR);
        foreach ($vectors as $index => $v) {
            $class = $v['function'] === 'qualifyPair' ? PairEngine::class : RelationshipPolicy::class;
            try {
                $actual = app($class)->{$v['function']}(...$v['args']);
                $this->assertFalse($v['error'], 'Expected rejection '.$index);
                $this->assertSame(json_encode($v['expected']), json_encode($actual), $index.' '.$v['function']);
            } catch (ValidationException|\InvalidArgumentException $e) {
                $this->assertTrue($v['error'], $index.' '.$v['function']);
            }
        }
    }
}
