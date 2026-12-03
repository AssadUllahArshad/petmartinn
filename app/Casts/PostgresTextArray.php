<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/** Database-neutral one-dimensional text arrays, with PostgreSQL text[] compatibility. */
class PostgresTextArray implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        return $this->decode($value);
    }

    public function decode(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        if (trim($value) === '[]') {
            return [];
        }
        if (is_string($value) && str_starts_with(trim($value), '[')) {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($decoded) || ! array_is_list($decoded)) {
                throw new InvalidArgumentException('Expected a one-dimensional text array.');
            }
            return $decoded;
        }
        if ($value === '{}') {
            return [];
        }
        if (! is_string($value) || ! str_starts_with($value, '{') || ! str_ends_with($value, '}')) {
            throw new InvalidArgumentException('Expected one-dimensional text array.');
        }
        $values = [];
        $token = '';
        $quoted = false;
        $wasQuoted = false;
        $escaped = false;
        for ($i = 1, $end = strlen($value) - 1; $i < $end; $i++) {
            $char = $value[$i];
            if ($escaped) {
                $token .= $char;
                $escaped = false;

                continue;
            }
            if ($char === '\\') {
                $escaped = true;

                continue;
            }
            if ($char === '"') {
                $quoted = ! $quoted;
                $wasQuoted = true;

                continue;
            }
            if (! $quoted && ($char === '{' || $char === '}')) {
                throw new InvalidArgumentException('Nested arrays are unsupported.');
            }
            if ($char === ',' && ! $quoted) {
                $values[] = ! $wasQuoted && strtoupper($token) === 'NULL' ? null : $token;
                $token = '';
                $wasQuoted = false;
            } else {
                $token .= $char;
            }
        }
        if ($quoted || $escaped) {
            throw new InvalidArgumentException('Unterminated text array value.');
        }
        $values[] = ! $wasQuoted && strtoupper($token) === 'NULL' ? null : $token;

        return $values;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException('Expected a list of strings or null.');
        }

        foreach ($value as $item) {
            if ($item !== null && (! is_string($item) || str_contains($item, "\0"))) {
                throw new InvalidArgumentException('Invalid text array member.');
            }
        }

        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
