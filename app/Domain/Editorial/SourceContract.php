<?php

namespace App\Domain\Editorial;

use Illuminate\Validation\ValidationException;

/** Validates the exported source-contract subset used by private research tools. */
class SourceContract
{
    public function parse(mixed $value, array $schema): mixed
    {
        $this->shape($value, $schema, 'evidence');

        return $value;
    }

    private function shape(mixed $value, array $schema, string $path): void
    {
        if (is_array($schema['type'] ?? null)) {
            $schema = ['anyOf' => array_map(fn ($type) => array_replace($schema, ['type' => $type]), $schema['type'])];
        }
        if (isset($schema['anyOf'])) {
            foreach ($schema['anyOf'] as $candidate) {
                try {
                    $this->shape($value, $candidate, $path);

                    return;
                } catch (ValidationException) {
                }
            }
            $this->fail('Invalid '.$path.' type.');
        }
        if (array_key_exists('const', $schema) && $value !== $schema['const'] || isset($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
            $this->fail('Invalid '.$path.' value.');
        }
        $type = $schema['type'] ?? null;
        $numeric = is_int($value) || is_float($value);
        $valid = match ($type) {
            'object' => $value instanceof \stdClass,'array' => is_array($value) && array_is_list($value),'string' => is_string($value),'null' => $value === null,'boolean' => is_bool($value),'number' => $numeric && is_finite((float) $value),'integer' => $numeric && is_finite((float) $value) && floor((float) $value) == (float) $value,null => true,default => false
        };
        if (! $valid) {
            $this->fail('Invalid '.$path.' type.');
        }
        if ($type === 'object') {
            $properties = (array) $value;
            if (array_diff($schema['required'] ?? [], array_keys($properties))) {
                $this->fail('Missing required '.$path.' fields.');
            }
            if (($schema['additionalProperties'] ?? true) === false && array_diff(array_keys($properties), array_keys($schema['properties'] ?? []))) {
                $this->fail('Unexpected '.$path.' fields.');
            }
            foreach ($properties as $key => $item) {
                if (isset($schema['properties'][$key])) {
                    $this->shape($item, $schema['properties'][$key], $path.'.'.$key);
                } elseif (is_array($schema['additionalProperties'] ?? null)) {
                    $this->shape($item, $schema['additionalProperties'], $path.'.'.$key);
                }
            }
        }
        if ($type === 'array') {
            if (count($value) < ($schema['minItems'] ?? 0) || isset($schema['maxItems']) && count($value) > $schema['maxItems']) {
                $this->fail('Not enough '.$path.' items.');
            }
            foreach ($value as $key => $item) {
                $this->shape($item, $schema['items'] ?? [], $path.'.'.$key);
            }
        }
        if ($type === 'string' && (mb_strlen($value) < ($schema['minLength'] ?? 0) || isset($schema['maxLength']) && mb_strlen($value) > $schema['maxLength'] || isset($schema['pattern']) && ! preg_match('~'.str_replace('~', '\\~', $schema['pattern']).'~uD', $value))) {
            $this->fail('Invalid '.$path.' text.');
        }
        if ($numeric && (isset($schema['minimum']) && $value < $schema['minimum'] || isset($schema['maximum']) && $value > $schema['maximum'] || isset($schema['exclusiveMinimum']) && $value <= $schema['exclusiveMinimum'] || isset($schema['exclusiveMaximum']) && $value >= $schema['exclusiveMaximum'])) {
            $this->fail('Invalid '.$path.' range.');
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['evidence' => $message]);
    }
}
