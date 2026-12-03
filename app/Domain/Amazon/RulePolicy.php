<?php

namespace App\Domain\Amazon;

class RulePolicy
{
    public function defaults(mixed $category, string $marketplace): array
    {
        $harness = (bool) preg_match('/harness/i', $category->name);

        return ['categoryId' => $category->id, 'marketplace' => $marketplace, 'categoryName' => $category->name, 'categoryPath' => $category->path, 'searchIndex' => 'PetSupplies', 'browseNodeId' => null, 'exactTerms' => $harness ? ['harness', 'harnesses'] : [strtolower($category->name)], 'excludedTerms' => $harness ? [str_starts_with($category->path, '/dogs') ? 'cat harness' : 'dog harness', 'horse', 'climbing', 'camera', 'human', 'replacement', 'adapter', 'harness clip', 'leash only'] : [], 'fallbacks' => $harness ? [['label' => 'No-Pull Harnesses', 'terms' => ['no pull harness', 'no pull harnesses']], ['label' => 'Walking Harnesses', 'terms' => ['walking harness', 'walking harnesses']], ['label' => 'Car Harnesses', 'terms' => ['car harness', 'car harnesses']], ['label' => 'Dog Walking Gear', 'terms' => ['dog walking gear', 'dog leash']]] : [], 'commissionRate' => null, 'commissionSource' => null, 'commissionVerifiedAt' => null, 'commissionValidUntil' => null, 'syncFields' => ['price', 'availability', 'images', 'brand']];
    }

    public function mockPath(array $rule): ?string
    {
        $map = ['harnesses' => 'harnesses', 'harness' => 'harnesses', 'no-pull-harnesses' => 'no-pull-harnesses', 'no-pull-harness' => 'no-pull-harnesses', 'walking-harnesses' => 'walking-harnesses', 'car-harnesses' => 'car-harnesses', 'leashes' => 'leashes', 'clothing' => 'clothing', 'hoodies' => 'hoodies', 'paw-protection' => 'paw-protection', 'dog-socks' => 'socks', 'socks' => 'socks', 'non-slip-socks' => 'non-slip-socks', 'paw-balm' => 'paw-balm', 'paw-pads' => 'paw-pads', 'paw-wax' => 'paw-wax', 'paw-boots' => 'paw-boots', 'dog-boots' => 'paw-boots', 'car-safety' => 'car-safety', 'seat-belts' => 'seat-belts', 'dogs' => 'dogs', 'cats' => 'cats'];
        $slug = basename($rule['categoryPath']);
        $name = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($rule['categoryName'])), '-');
        $key = $map[$slug] ?? $map[$name] ?? null;
        if (! $key) {
            return null;
        }

        return in_array($key, ['dogs', 'cats'], true) ? '/'.$key : (str_starts_with($rule['categoryPath'], '/cats') ? '/cats/' : '/dogs/').$key;
    }

    public function mockItems(array $rule): array
    {
        static $catalogs;
        $catalogs ??= json_decode(file_get_contents(database_path('schema/amazon-mock-catalogs.json')), true, 512, JSON_THROW_ON_ERROR);
        $path = $this->mockPath($rule);

        return array_map(fn ($item) => array_replace($item, ['marketplace' => $rule['marketplace']]), $catalogs[$path ?? ''] ?? []);
    }

    public function commission(array $items, array $rule, bool $mock, ?int $asOf = null): array
    {
        $asOf ??= time();
        if (collect($items)->contains(fn ($i) => $i['mock'] !== $mock)) {
            throw new \InvalidArgumentException('Mock fixtures and live Amazon data cannot be mixed');
        }$rate = $rule['commissionRate'];
        $valid = $rate !== null && is_finite((float) $rate) && $rate >= 0 && $rate <= 1 && ! empty($rule['commissionSource']) && ! empty($rule['commissionVerifiedAt']) && strtotime($rule['commissionVerifiedAt']) !== false && strtotime($rule['commissionVerifiedAt']) <= $asOf && ! empty($rule['commissionValidUntil']) && strtotime($rule['commissionValidUntil']) > $asOf;

        return array_map(fn ($item) => array_replace($item, $mock ? ['commissionSource' => 'Simulated fixture commission; not an Amazon rate'] : ['commissionRate' => $valid ? $rate : null, 'commissionSource' => $valid ? $rule['commissionSource'] : null]), $items);
    }

    public function syncPatch(array $item, array $fields): array
    {
        $patch = ['amazonLastSyncAt' => now(), 'amazonExpiresAt' => now()->addDay(), 'amazonSyncStatus' => $item['mock'] ? 'MOCK_SYNCED' : 'SYNCED'];
        if (in_array('price', $fields, true)) {
            $patch += ['price' => $item['price'], 'amazonCommissionRate' => $item['commissionRate'], 'amazonCommissionSource' => $item['commissionSource'], 'estimatedCommissionPerSale' => $item['price'] !== null && $item['commissionRate'] !== null ? $item['price'] * $item['commissionRate'] : null];
            if ($item['currency']) {
                $patch['currency'] = $item['currency'];
            }
        }
        if (in_array('availability', $fields, true)) {
            $patch['amazonAvailability'] = $item['availability'];
        }if (in_array('images', $fields, true)) {
            $patch += ['mainImage' => $item['image'] ?? '', 'imageAlt' => $item['image'] ? $item['title'] : ''];
        }if (in_array('brand', $fields, true)) {
            $patch['amazonBrandName'] = $item['brand'];
        }

        return $patch;
    }
}
