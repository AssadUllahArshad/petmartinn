<?php

namespace App\Domain\Evidence;

use App\Models\AdminUser;
use App\Models\ContentCluster;
use App\Models\EditorialRecord;
use App\Models\EvidenceSource;
use App\Models\Media;
use App\Models\Product;
use App\Models\ProductSpec;
use App\Models\UseCase;
use Illuminate\Validation\ValidationException;

class FoundationMetadata
{
    public function blank(): \stdClass
    {
        return (object) ['version' => 'product-truth-v1', 'product_status' => 'UNKNOWN', 'profile' => null, 'references' => [], 'images' => [], 'claims' => [], 'methodology' => 'EDITORIAL_RESEARCH', 'test_evidence_ids' => [], 'affiliate_status' => 'MISSING', 'affiliate_last_checked' => null, 'editorial_approved_by' => null];
    }

    public function parse(mixed $metadata): object
    {
        static $reference;
        $reference ??= json_decode(file_get_contents(database_path('schema/foundation-reference.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->validateShape($metadata, $reference['schema'], 'metadata');
        if ($metadata->methodology === 'HANDS_ON_TESTED' && ! count($metadata->test_evidence_ids)) {
            $this->fail('Hands-on methodology requires documented test evidence.');
        }

        return $metadata;
    }

    private function validateShape(mixed $value, array $schema, string $path): void
    {
        if (is_array($schema['type'] ?? null)) {
            $this->validateShape($value, ['anyOf' => array_map(fn ($type) => array_replace($schema, ['type' => $type]), $schema['type'])], $path);

            return;
        }
        if (isset($schema['anyOf'])) {
            foreach ($schema['anyOf'] as $choice) {
                try {
                    $this->validateShape($value, $choice, $path);

                    return;
                } catch (ValidationException) {
                }
            }$this->fail($path.' does not match its declared type.');
        }
        if (array_key_exists('const', $schema) && $value !== $schema['const'] || isset($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
            $this->fail('Invalid '.$path.'.');
        }
        $type = $schema['type'] ?? null;
        $valid = match ($type) {
            'object' => $value instanceof \stdClass,'array' => is_array($value) && array_is_list($value),'string' => is_string($value),'null' => $value === null,'boolean' => is_bool($value),'number' => is_int($value) || is_float($value),'integer' => is_int($value),null => true,default => false
        };
        if (! $valid) {
            $this->fail($path.' does not match its declared type.');
        }
        if ($type === 'object') {
            $props = (array) $value;
            foreach ($schema['required'] ?? [] as $key) {
                if (! array_key_exists($key, $props)) {
                    $this->fail($path.'.'.$key.' is required.');
                }
            }if (($schema['additionalProperties'] ?? true) === false && array_diff(array_keys($props), array_keys($schema['properties'] ?? []))) {
                $this->fail('Unexpected '.$path.' fields.');
            }foreach ($props as $key => $v) {
                if (isset($schema['properties'][$key])) {
                    $this->validateShape($v, $schema['properties'][$key], $path.'.'.$key);
                }
            }
        }
        if ($type === 'array') {
            foreach ($value as $i => $item) {
                $this->validateShape($item, $schema['items'] ?? [], $path.'.'.$i);
            }
        }
        if ($type === 'string') {
            if (isset($schema['minLength']) && mb_strlen($value) < $schema['minLength']) {
                $this->fail($path.' is too short.');
            }if (isset($schema['pattern']) && ! preg_match('~'.str_replace('~', '\\~', $schema['pattern']).'~uD', $value)) {
                $this->fail('Invalid '.$path.'.');
            }if (($schema['format'] ?? '') === 'uri' && (! filter_var($value, FILTER_VALIDATE_URL) || ! in_array(strtolower(parse_url($value, PHP_URL_SCHEME) ?? ''), ['https', 'http', 'ftp'], true))) {
                $this->fail('Invalid '.$path.' URL.');
            }
        }
    }

    public function references(object $metadata, string $productId, AdminUser $actor): void
    {
        $reference = json_decode(file_get_contents(database_path('schema/foundation-reference.json')), true, 512, JSON_THROW_ON_ERROR);
        $facts = app(FoundationPolicy::class)->resolve(ProductSpec::where('productId', $productId)->with('source')->get()->all());
        $declared = collect($facts)->first(fn ($f) => $f['key'] === 'product_type' && $f['value'] !== null)['value'] ?? null;
        if ($metadata->profile && $declared && $declared !== $metadata->profile) {
            $this->fail('Spec profile conflicts with verified product type.');
        }
        foreach ($metadata->references as $ref) {
            $exists = false;
            if ($ref->kind === 'NORMALIZED_PRODUCT_TYPE') {
                $row = collect($reference['owners']['types'])->firstWhere('id', $ref->id);
                $exists = $row !== null;
                if (($row['ambiguous'] ?? false) && $ref->review_status === 'RESOLVED') {
                    $this->fail('Ambiguous taxonomy needs separate source-backed reconciliation; no product form may guess species.');
                }
            } elseif ($ref->kind === 'NORMALIZED_KEYWORD') {
                $exists = in_array($ref->id, $reference['owners']['keywords'], true);
            } elseif ($ref->kind === 'SPECIES') {
                $exists = in_array($ref->id, ['DOG', 'CAT', 'BIRD', 'FISH', 'SMALL_PET', 'REPTILE', 'HORSE'], true);
            } else {
                $exists = match ($ref->kind) {
                    'PRODUCT' => Product::whereKey($ref->id)->exists(),'USE_CASE' => UseCase::whereKey($ref->id)->exists(),'CLUSTER' => ContentCluster::whereKey($ref->id)->exists(),default => false
                };
            }if (! $exists) {
                $this->fail('Reference does not resolve to its declared canonical owner.');
            }if ($ref->review_status === 'RESOLVED' && ! count($ref->evidence_source_ids)) {
                $this->fail('Resolved reference requires evidence.');
            }$this->sources($ref->evidence_source_ids, 'reference');
        }
        foreach ($metadata->images as $image) {
            if ($image->product_id !== $productId) {
                $this->fail('Image belongs to another product.');
            }if ($image->media_id && ! Media::whereKey($image->media_id)->exists()) {
                $this->fail('Unknown media identity.');
            }$this->sources(array_filter([$image->source_id, ...$image->rights_evidence_source_ids]), 'image');
            if (in_array($image->rights_status, ['OWNER_SUPPLIED', 'OFFICIAL_ALLOWED', 'LICENSED'], true) && (! count($image->rights_evidence_source_ids) || $actor->role !== 'OWNER')) {
                $this->fail('Rights clearance requires owner approval and actual evidence.');
            }
        }
        foreach ($metadata->test_evidence_ids as $id) {
            $evidence = EditorialRecord::find($id);
            if (! $evidence || $evidence->kind !== 'hands-on-test-evidence' || data_get($evidence->data, 'status') !== 'VERIFIED') {
                $this->fail('Actual verified test evidence required.');
            }
        }
        if ($metadata->editorial_approved_by && ($actor->role !== 'OWNER' || $metadata->editorial_approved_by !== $actor->id)) {
            $this->fail('Approval must identify the actual approving owner.');
        }foreach ($metadata->claims as $claim) {
            $this->sources($claim->source_ids, 'claim');
            if ($claim->editorial_status === 'APPROVED' && ! $metadata->editorial_approved_by) {
                $this->fail('Claim approval requires real editorial approval.');
            }
        }
    }

    private function sources(array $ids, string $kind): void
    {
        foreach ($ids as $id) {
            if (! EvidenceSource::whereKey($id)->exists()) {
                $this->fail('Unknown '.$kind.' evidence source.');
            }
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['metadata' => $message]);
    }
}
