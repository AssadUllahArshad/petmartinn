<?php

namespace App\Domain\Admin;

use App\Casts\JsonNull;
use App\Domain\EvidenceIntake\IntakePolicy;
use App\Models\LegacyModel;
use Carbon\CarbonImmutable;

class SourceSnapshot
{
    public function scalar(LegacyModel $model): array
    {
        static $models;
        $models ??= json_decode(file_get_contents(database_path('schema/model-map.json')), true, 512, JSON_THROW_ON_ERROR);
        $attributes = $model->getAttributes();
        $result = [];
        foreach ($models[$model->getTable()]['fields'] as $field) {
            $key = $field['name'];
            if (array_key_exists($key, $attributes)) {
                $value = $this->normalize($model->{$key});
                if ($field['type'] === 'Decimal' && $value !== null) {
                    $value = str_contains((string) $value, '.') ? rtrim(rtrim((string) $value, '0'), '.') : (string) $value;
                    $value = $value === '-0' ? '0' : $value;
                }
                $result[$key] = $value;
            }
        }

        return $result;
    }

    public function normalize(mixed $value): mixed
    {
        if ($value instanceof JsonNull) {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc()->format('Y-m-d\TH:i:s.v\Z');
        }
        if (is_array($value)) {
            return array_map($this->normalize(...), $value);
        }
        if ($value instanceof \stdClass) {
            $result = new \stdClass;
            foreach ((array) $value as $key => $item) {
                $result->{$key} = $this->normalize($item);
            }

            return $result;
        }

        return $value;
    }

    public function json(mixed $value): string
    {
        return app(IntakePolicy::class)->json($this->normalize($value));
    }
}
