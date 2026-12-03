<?php

namespace Tests\Unit;

use App\Casts\JsonValue;
use App\Casts\PostgresTextArray;
use App\Models\ContentProduct;
use App\Models\Product;
use PHPUnit\Framework\TestCase;

class LegacyCastsTest extends TestCase
{
    public function test_text_array_preserves_commas_quotes_backslashes_null_and_empty_strings(): void
    {
        $cast = new PostgresTextArray;
        $model = new Product;
        $input = ['plain', 'comma,value', 'quote"value', 'back\\slash', '', 'NULL', null, '猫'];
        $encoded = $cast->set($model, 'keywords', $input, []);
        $this->assertSame($input, $cast->get($model, 'keywords', $encoded, []));
        $this->assertSame(['a,b', 'a\\b'], $cast->get($model, 'keywords', '{a\\,b,a\\\\b}', []));
        $this->assertSame([], $cast->get($model, 'keywords', '{}', []));
        $this->assertNull($cast->get($model, 'keywords', null, []));
    }

    public function test_json_preserves_empty_objects_arrays_and_knowledge_values(): void
    {
        $cast = new JsonValue;
        $model = new Product;
        $input = '{"emptyObject":{},"emptyArray":[],"unknown":null,"verifiedFalse":false,"zero":0}';
        $value = $cast->get($model, 'research', $input, []);
        $this->assertInstanceOf(\stdClass::class, $value->emptyObject);
        $this->assertSame([], $value->emptyArray);
        $this->assertNull($value->unknown);
        $this->assertFalse($value->verifiedFalse);
        $this->assertSame(0, $value->zero);
        $this->assertSame($input, $cast->set($model, 'research', $value, []));
    }

    public function test_composite_model_refuses_unsafe_instance_mutation(): void
    {
        $this->expectException(\LogicException::class);
        (new ContentProduct)->delete();
    }
}
