<?php

namespace App\Domain\Suitability;

use Illuminate\Validation\ValidationException;

class Contracts
{
    public function parse(string $kind, mixed $input): array
    {
        static $schemas;
        $schemas ??= json_decode(file_get_contents(database_path('schema/suitability-reference.json')), true, 512, JSON_THROW_ON_ERROR)['schemas'];
        $value = is_array($input) ? json_decode(json_encode((object) $input, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR) : $input;
        $this->shape($value, $schemas[$kind], $kind);
        $data = json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        if ($kind === 'subject' && isset($data['girth']) && ! isset($data['unit'])) {
            $this->fail('Measurement unit required');
        }
        if ($kind === 'method') {
            $ids = [];
            foreach ($data['requirements'] as $r) {
                if (in_array($r['requirement_id'], $ids, true)) {
                    $this->fail('Duplicate requirement ID');
                }
                $ids[] = $r['requirement_id'];
                if ($r['use_case_id'] !== $data['use_case_id'] || $r['method_version'] !== $data['version']) {
                    $this->fail('Requirement/method identity mismatch');
                }
                if (in_array($r['requirement_type'], ['HARD_REQUIREMENT', 'EVIDENCE_REQUIREMENT'], true) && ! $r['required_for_eligibility']) {
                    $this->fail('Hard and evidence requirements must be decision-critical');
                }
                if ($r['required_for_eligibility'] && $r['missing_data_behavior'] === 'OPTIONAL_FIELD_IGNORED') {
                    $this->fail('Critical requirements cannot silently ignore missing data');
                }
                if ($r['weight'] > 0 && (! in_array($r['requirement_type'], ['SOFT_REQUIREMENT', 'PREFERENCE'], true) || $r['scoring_behavior'] !== 'BOOLEAN_PASS')) {
                    $this->fail('Numeric contribution must be an explicit normalized attribute preference');
                }
                if (preg_match('/^(?:price|rating|review_count|commission|affiliate|sales|earnings|ctr|cpc|search_volume|keyword|popularity|evidence_coverage|evidence_completeness)/i', $r['product_spec_key'])) {
                    $this->fail('Demand, affiliate, ratings and documentation quantity cannot determine suitability');
                }
            }
            foreach (['species' => $data['species'], 'product_type' => $data['product_family']] as $key => $expected) {
                if (! collect($data['requirements'])->contains(fn ($r) => $r['product_spec_key'] === $key && $r['requirement_type'] === 'EXCLUSION' && $r['comparison_operator'] === 'NEQ' && $r['threshold'] === $expected && $r['required_for_eligibility'])) {
                    $this->fail('Explicit species and family disqualifiers required');
                }
            }
            if ($data['scoring_enabled'] && ($data['mode'] !== 'RANKED_ELIGIBILITY' || array_sum(array_column($data['requirements'], 'weight')) != 100 || ! $data['score_name'])) {
                $this->fail('Numeric methods need a named interpretable score and weights totaling 100');
            }
            if (! $data['scoring_enabled'] && collect($data['requirements'])->contains(fn ($r) => $r['weight'] != 0)) {
                $this->fail('Binary methods have no hidden numeric weights');
            }
            if ($data['score_name'] && preg_match('/star|rating|editor|overall|performance|safest|vet recommended|clinically|prevents injury|prevents choking/i', $data['score_name'])) {
                $this->fail('Unsupported score/claim label');
            }
        }

        return $data;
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
                }
            }
        }
        if ($type === 'array') {
            if (count($value) < ($schema['minItems'] ?? 0)) {
                $this->fail('Not enough '.$path.' items.');
            }
            foreach ($value as $key => $item) {
                $this->shape($item, $schema['items'] ?? [], $path.'.'.$key);
            }
        }
        if ($type === 'string' && (mb_strlen($value) < ($schema['minLength'] ?? 0) || isset($schema['pattern']) && ! preg_match('~'.str_replace('~', '\\~', $schema['pattern']).'~uD', $value))) {
            $this->fail('Invalid '.$path.' text.');
        }
        if ($numeric && (isset($schema['minimum']) && $value < $schema['minimum'] || isset($schema['maximum']) && $value > $schema['maximum'] || isset($schema['exclusiveMinimum']) && $value <= $schema['exclusiveMinimum'] || isset($schema['exclusiveMaximum']) && $value >= $schema['exclusiveMaximum'])) {
            $this->fail('Invalid '.$path.' range.');
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['decision' => $message]);
    }
}
