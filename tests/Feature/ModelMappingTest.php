<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Product;
use Tests\TestCase;

class ModelMappingTest extends TestCase
{
    public function test_all_reviewed_models_have_explicit_table_key_and_scalar_mappings(): void
    {
        $map = json_decode(file_get_contents(database_path('schema/model-map.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(38, $map);
        foreach ($map as $name => $definition) {
            $class = 'App\\Models\\'.$name;
            $model = new $class;
            $this->assertSame($name, $model->getTable());
            $this->assertFalse($model->getIncrementing());
            $this->assertSame('string', $model->getKeyType());
            if (count($definition['primary_key']) === 1) {
                $this->assertSame($definition['primary_key'][0], $model->getKeyName());
            }
            foreach ($definition['relations'] as $relation) {
                $this->assertTrue(method_exists($model, $relation['field']), $name.'.'.$relation['field']);
            }
            foreach ($definition['fields'] as $field) {
                if ($field['array'] || in_array($field['type'], ['Json', 'Decimal', 'DateTime', 'Boolean', 'Int', 'Float'])) {
                    $this->assertArrayHasKey($field['name'], $model->getCasts());
                }
            }
        }
    }

    public function test_money_is_not_cast_to_float_and_json_objects_survive_hydration(): void
    {
        $product = new Product;
        $product->setRawAttributes(['price' => '12345678.90', 'research' => '{"empty":{},"unknown":null}', 'keywords' => '{"with,comma","NULL",NULL}']);
        $this->assertSame('12345678.90', $product->price);
        $this->assertInstanceOf(\stdClass::class, $product->research->empty);
        $this->assertSame(['with,comma', 'NULL', null], $product->keywords);
    }

    public function test_password_hash_is_hidden_and_legacy_auth_field_is_explicit(): void
    {
        $admin = new AdminUser;
        $admin->setRawAttributes(['id' => 'known-id', 'passwordHash' => 'secret-hash']);
        $this->assertSame('passwordHash', $admin->getAuthPasswordName());
        $this->assertArrayNotHasKey('passwordHash', $admin->toArray());
    }
}
