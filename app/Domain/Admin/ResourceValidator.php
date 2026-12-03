<?php

namespace App\Domain\Admin;

use App\Domain\Editorial\ClusterPolicy;
use App\Domain\Editorial\ContentBlocks;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ResourceValidator
{
    public function __construct(private ResourceRegistry $registry, private ContentBlocks $blocks) {}

    public function validate(string $resource, array $patch, bool $creating): array
    {
        $schema = $this->registry->schema($resource);
        if ($resource === 'users') {
            return Validator::make($patch, ['name' => ($creating ? 'required' : 'sometimes').'|string|min:2|max:240', 'email' => ($creating ? 'required' : 'sometimes').'|email|max:254', 'password' => ($creating ? 'required' : 'sometimes').'|string|min:12|max:200', 'role' => [$creating ? 'required' : 'sometimes', Rule::in(['OWNER', 'EDITOR'])], 'active' => 'sometimes|boolean'])->validate();
        }
        $allowed = [...array_keys($schema), 'expectedUpdatedAt', 'allowMissingAffiliateLinks'];
        if (array_diff(array_keys($patch), $allowed)) {
            throw ValidationException::withMessages(['record' => 'This request contains fields that cannot be edited in this resource.']);
        }
        $rules = [];
        foreach ($schema as $key => $definition) {
            if (! array_key_exists($key, $patch)) {
                continue;
            }
            $types = $this->types($definition);
            $rules[$key] = ['sometimes'];
            if (in_array('null', $types, true)) {
                $rules[$key][] = 'nullable';
            }
            $type = current(array_diff($types, ['null']));
            if ($type === 'string') {
                $rules[$key][] = 'string';
            }
            if ($type === 'boolean') {
                $rules[$key][] = 'boolean';
            }
            if ($type === 'number') {
                $rules[$key][] = 'numeric';
            }
            if ($type === 'integer') {
                $rules[$key][] = 'integer';
            }
            if ($type === 'array') {
                $rules[$key][] = 'array';
            }
            if (isset($definition['enum'])) {
                $rules[$key][] = Rule::in($definition['enum']);
            }
            foreach (['minLength' => 'min', 'maxLength' => 'max', 'minimum' => 'min', 'maximum' => 'max'] as $limit => $rule) {
                if (isset($definition[$limit])) {
                    $rules[$key][] = $rule.':'.$definition[$limit];
                }
            }
            if (isset($definition['pattern'])) {
                $rules[$key][] = 'regex:~'.str_replace('~', '\\~', $definition['pattern']).'~u';
            }
            if ($type === 'array' && ($definition['items']['type'] ?? '') === 'string') {
                $rules[$key.'.*'] = ['string'];
            }
        }
        if ($creating) {
            foreach (['title', 'name', 'slug', 'primaryTopic', 'label', 'href'] as $key) {
                if (isset($schema[$key])) {
                    $rules[$key] = [...($rules[$key] ?? []), 'required', 'string'];
                }
            }
        }
        Validator::make($patch, $rules)->validate();
        if ($resource === 'clusters') {
            foreach (['targets', 'qualification', 'planning'] as $group) {
                if (! array_key_exists($group, $patch)) {
                    continue;
                }
                $value = $patch[$group];
                if (! is_object($value) && (! is_array($value) || array_is_list($value) && $value !== [])) {
                    throw ValidationException::withMessages([$group => 'Enter an object.']);
                }
                foreach ((array) $value as $key => $item) {
                    $valid = match ($group) {
                        'qualification' => is_bool($item),
                        'planning' => is_string($item) || is_array($item) && array_is_list($item) && collect($item)->every(fn ($text) => is_string($text)),
                        'targets' => ! in_array($key, ClusterPolicy::TARGETS, true) || (is_int($item) || is_float($item) && is_finite($item) && floor($item) === $item) && $item >= 0 && $item <= 100,
                    };
                    if (! $valid) {
                        throw ValidationException::withMessages([$group.'.'.$key => 'Enter a valid cluster planning value.']);
                    }
                }
            }
        }
        if (isset($patch['slug']) && ! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $patch['slug'])) {
            throw ValidationException::withMessages(['slug' => 'Use lowercase words separated by hyphens.']);
        }
        foreach (['affiliateUrl', 'mainImage', 'image', 'logo', 'href'] as $key) {
            if (! empty($patch[$key]) && ! $this->blocks->safeUrl($patch[$key], $key !== 'affiliateUrl')) {
                throw ValidationException::withMessages([$key => 'Enter a safe URL.']);
            }
        }
        foreach (['seo', 'aeo', 'research', 'production', 'specialized', 'socialLinks', 'qualification', 'targets', 'planning'] as $key) {
            if (isset($patch[$key]) && (! is_array($patch[$key]) && ! is_object($patch[$key]) || strlen(json_encode($patch[$key])) > 200000)) {
                throw ValidationException::withMessages([$key => 'Enter a structured object within the size limit.']);
            }
        }
        foreach (['price', 'oldPrice', 'rating', 'reviewCount'] as $key) {
            if (isset($patch[$key]) && (! is_numeric($patch[$key]) || (float) $patch[$key] < 0)) {
                throw ValidationException::withMessages([$key => 'Enter a nonnegative number or leave unknown.']);
            }
        }
        if (isset($patch['rating']) && (float) $patch['rating'] > 5) {
            throw ValidationException::withMessages(['rating' => 'Ratings must be at most 5.']);
        }
        if (isset($patch['path']) && (! preg_match('~^/[a-z0-9/-]+$~D', $patch['path']) || str_contains($patch['path'], '//') || str_ends_with($patch['path'], '/'))) {
            throw ValidationException::withMessages(['path' => 'Use a lowercase path without double or trailing slashes.']);
        }

        return $patch;
    }

    private function types(array $definition): array
    {
        $types = (array) ($definition['type'] ?? []);
        foreach ($definition['anyOf'] ?? [] as $option) {
            $types = [...$types, ...$this->types($option)];
        }

        return array_values(array_unique($types));
    }
}
