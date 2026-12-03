<?php

namespace App\Domain\Amazon;

use App\Domain\Editorial\ContentBlocks;
use App\Exceptions\AmazonApiException;
use App\Models\AdminUser;
use App\Models\AmazonExclusion;
use App\Models\AmazonImportRule;
use App\Models\AmazonLog;
use App\Models\AmazonSearchBatch;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CatalogService
{
    public function __construct(private RulePolicy $policy, private CreatorsClient $client, private Ranking $ranking) {}

    private function actor(bool $owner = false): AdminUser
    {
        $actor = AdminUser::findOrFail(Auth::id());
        abort_unless($actor->active && in_array($actor->role, $owner ? ['OWNER'] : ['OWNER', 'EDITOR'], true), 403);

        return $actor;
    }

    public function log(string $kind, string $status, string $message, ?string $adminId = null, array $extra = []): void
    {
        $log = new AmazonLog;
        $log->forceFill(['kind' => $kind, 'status' => $status, 'message' => $message, 'adminId' => $adminId, ...array_intersect_key($extra, array_flip(['asin', 'categoryId', 'marketplace']))])->save();
    }

    public function rule(string $categoryId): array
    {
        $category = Category::find($categoryId);
        if (! $category) {
            $this->fail('Select an existing Petsmartinn category');
        }$defaults = $this->policy->defaults($category, config('amazon.marketplace'));
        $saved = AmazonImportRule::where('categoryId', $categoryId)->where('marketplace', config('amazon.marketplace'))->first();
        if (! $saved) {
            return $defaults;
        }$data = $saved->attributesToArray();
        $data['fallbacks'] = json_decode(json_encode($saved->fallbacks), true);
        foreach (['commissionVerifiedAt', 'commissionValidUntil'] as $key) {
            $data[$key] = $saved->{$key}?->utc()->format('Y-m-d\TH:i:s.v\Z');
        }

        return [...$defaults, ...$data, 'categoryName' => $category->name, 'categoryPath' => $category->path];
    }

    public function search(array $input): array
    {
        $actor = $this->actor();
        app(CacheExpiry::class)->expire();
        $query = $this->finder($input);
        $rule = $this->rule($query['categoryId']);
        $mock = config('amazon.mock') === true;
        if (! $mock && ! $this->client->configured()) {
            throw new AmazonApiException('NOT_CONFIGURED');
        }if (! $mock && config('amazon.analysis_approved') !== true) {
            $this->fail('Live ranking requires operator confirmation of Amazon analysis approval in server configuration.');
        }
        $limited = fn () => $this->log('rate_limit', 'WARN', 'Creators API requested a retry after rate limiting', $actor->id, ['categoryId' => $rule['categoryId'], 'marketplace' => config('amazon.marketplace')]);
        $response = $mock ? ['items' => $this->policy->mockItems($rule), 'partialErrors' => 0] : $this->client->search($rule, trim($rule['categoryName'].' '.$query['keywords']), $query['maxResults'], $limited);
        $items = $this->policy->commission($response['items'], $rule, $mock);
        $partial = $response['partialErrors'];
        $existing = [];
        foreach (Product::whereNotNull('amazonAsin')->withCount('clicks')->get() as $product) {
            $existing[$product->amazonAsin] = ['id' => $product->id, 'performance' => ['affiliateClicks' => $product->clicks_count, 'outboundCtr' => $product->outboundCtr, 'observedConversionRate' => $product->observedConversionRate, 'observedEarnings' => $product->observedEarnings === null ? null : (float) $product->observedEarnings, 'earningsPerClick' => $product->earningsPerClick === null ? null : (float) $product->earningsPerClick, 'source' => $product->performanceSource, 'measuredAt' => $product->performanceMeasuredAt?->toIso8601String(), 'windowStart' => $product->performanceWindowStart?->toIso8601String(), 'windowEnd' => $product->performanceWindowEnd?->toIso8601String()]];
        }
        $excluded = AmazonExclusion::where('categoryId', $rule['categoryId'])->where('marketplace', config('amazon.marketplace'))->pluck('asin')->all();
        $rank = function () use (&$items, $excluded, $rule, $query, $existing): array {
            return $this->ranking->rank(array_values(array_filter($items, fn ($p) => ! in_array($p['asin'], $excluded, true))), $rule, $query, $existing);
        };
        $results = $rank();
        $fallbacks = [];
        if (! $mock && $query['allowFallback'] && (! $query['onlyExact'] || ! $results)) {
            foreach ($rule['fallbacks'] as $fallback) {
                $r = $this->client->search([...$rule, 'browseNodeId' => $fallback['browseNodeId'] ?? null], trim($fallback['label'].' '.$query['keywords']), $query['maxResults'], $limited);
                $byAsin = [];
                foreach ([...$items, ...$r['items']] as $item) {
                    $byAsin[$item['asin']] = $item;
                }$items = $this->policy->commission(array_values($byAsin), $rule, $mock);
                $partial += $r['partialErrors'];
                $fallbacks[] = $fallback['label'];
                $results = $rank();
                if ($query['onlyExact'] && $results || ! $query['onlyExact'] && count($results) >= $query['maxResults']) {
                    break;
                }
            }
        }
        $batch = new AmazonSearchBatch;
        $batch->forceFill(['adminId' => $actor->id, 'categoryId' => $rule['categoryId'], 'marketplace' => config('amazon.marketplace'), 'mock' => $mock, 'query' => $query, 'results' => $results, 'expiresAt' => now()->addHour()])->save();
        $this->log('search', $partial ? 'WARN' : 'OK', ($mock ? 'Mock' : 'Creators API').' search returned '.count($results).' eligible results'.($partial ? '; '.$partial.' partial API errors' : ''), $actor->id, ['categoryId' => $rule['categoryId'], 'marketplace' => config('amazon.marketplace')]);
        if ($partial) {
            $this->log('api_error', 'WARN', 'Creators API returned partial item errors; incomplete items were omitted', $actor->id);
        }

        return ['primaryKeyword' => $query['keywords'] ?: $rule['categoryName'], 'batchId' => $batch->id, 'results' => $results, 'mock' => $mock, 'expiresAt' => $batch->expiresAt->utc()->format('Y-m-d\TH:i:s.v\Z'), 'fallbackQueries' => $fallbacks, 'rule' => ['categoryName' => $rule['categoryName'], 'exactTerms' => $rule['exactTerms'], 'commissionConfigured' => collect($results)->contains(fn ($p) => $p['commissionRate'] !== null)]];
    }

    private function selection(array $input, AdminUser $actor): array
    {
        $value = Validator::make($input, ['batchId' => 'required|string|max:200', 'asins' => 'required|array|min:1|max:100', 'asins.*' => 'required|string|regex:/^[A-Z0-9]{10}$/D'])->validate();
        $batch = AmazonSearchBatch::whereKey($value['batchId'])->where('adminId', $actor->id)->where('expiresAt', '>', now())->lockForUpdate()->first();
        if (! $batch) {
            $this->fail('Search preview expired or belongs to another administrator. Search again.');
        }if ($batch->mock !== config('amazon.mock') || $batch->marketplace !== config('amazon.marketplace')) {
            $this->fail('Amazon mode or marketplace changed. Search again.');
        }$results = json_decode(json_encode($batch->results), true);
        $rows = [];
        foreach (array_unique($value['asins']) as $asin) {
            $item = collect($results)->firstWhere('asin', $asin);
            if (! $item) {
                $this->fail('Product is not in this authorized search preview');
            }$rows[] = $item;
        }

        return [$batch, $rows];
    }

    public function import(array $input): array
    {
        $actor = $this->actor();

        return DB::transaction(function () use ($input, $actor) {
            // Different authorized batches can contain the same ASIN. Serialize the
            // bounded write phase so the second import observes the committed row.
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['petsmartinn:amazon:import']);
            [$batch,$rows] = $this->selection($input, $actor);
            $imported = [];
            $duplicates = [];
            $rule = $this->rule($batch->categoryId);
            foreach ($rows as $p) {
                if (AmazonExclusion::where('categoryId', $batch->categoryId)->where('asin', $p['asin'])->where('marketplace', $p['marketplace'])->exists()) {
                    $this->fail('An excluded result cannot be imported. Search again.');
                }if (! Category::whereKey($p['destinationCategoryId'])->exists()) {
                    $this->fail('Destination category is no longer available');
                }if (Product::where('amazonAsin', $p['asin'])->exists()) {
                    $duplicates[] = $p['asin'];
                    $this->log('duplicate', 'SKIPPED', 'ASIN already imported; existing record was preserved', $actor->id, ['asin' => $p['asin']]);

                    continue;
                }
                $created = DB::transaction(function () use ($p, $batch, $rule, $actor) {
                    $product = new Product;
                    $product->forceFill(['title' => $p['title'], 'slug' => ($this->slug($p['title'], 110) ?: 'amazon-product').'-'.strtolower($p['asin']), 'source' => $p['mock'] ? 'AMAZON_MOCK' : 'AMAZON', 'amazonTitleManaged' => ! $p['mock'], 'amazonAsin' => $p['asin'], 'amazonMarketplace' => $p['marketplace'], 'amazonProductUrl' => $p['productUrl'], 'amazonAffiliateUrl' => $p['affiliateUrl'], 'amazonCategory' => $p['categoryMatch'] === 'Exact category' ? $rule['categoryName'] : $p['categoryMatch'], 'amazonCommissionRate' => $p['commissionRate'], 'amazonCommissionSource' => $p['commissionSource'], 'estimatedCommissionPerSale' => $p['estimatedCommissionPerSale'], 'amazonOpportunityScore' => $p['opportunityScore'], 'amazonManagedFields' => $rule['syncFields'], 'amazonLastSyncAt' => now(), 'amazonExpiresAt' => now()->addDay(), 'amazonSyncStatus' => $p['mock'] ? 'MOCK_IMPORTED' : 'IMPORTED', 'amazonAvailability' => $p['availability'], 'amazonBrandName' => $p['brand'], 'brandId' => $this->brand($p['brand']), 'mainImage' => $p['image'] ?? '', 'imageAlt' => $p['image'] ? $p['title'] : '', 'price' => $p['price'], 'currency' => $p['currency'] ?: 'USD', 'rating' => $p['rating'], 'reviewCount' => $p['reviewCount'], 'status' => 'DRAFT', 'isDemo' => $p['mock'], 'merchant' => 'Amazon', 'affiliateUrl' => $p['affiliateUrl'], 'seo' => ['primaryKeyword' => data_get($batch->query, 'keywords') ?: $rule['categoryName']]])->save();
                    DB::table('ProductCategory')->insert(['productId' => $product->id, 'categoryId' => $p['destinationCategoryId'], 'primary' => true]);
                    $this->images($product, $p);
                    $audit = new AuditLog;
                    $audit->forceFill(['adminId' => $actor->id, 'action' => 'amazon_imported', 'entity' => 'products', 'entityId' => $product->id])->save();

                    return $product;
                });
                $imported[] = ['asin' => $p['asin'], 'id' => $created->id];
                $this->log('import', 'OK', ($p['mock'] ? 'Mock fixture' : 'Amazon product').' imported as Draft', $actor->id, ['asin' => $p['asin'], 'categoryId' => $p['destinationCategoryId'], 'marketplace' => $p['marketplace']]);
            }

            return compact('imported', 'duplicates');
        });
    }

    public function exclude(array $input): array
    {
        $actor = $this->actor();

        return DB::transaction(function () use ($input, $actor) {
            [$batch,$rows] = $this->selection($input, $actor);
            foreach ($rows as $p) {
                $query = ['categoryId' => $batch->categoryId, 'asin' => $p['asin'], 'marketplace' => $p['marketplace']];
                if (! AmazonExclusion::where($query)->exists()) {
                    $record = new AmazonExclusion;
                    $record->forceFill($query)->save();
                }
            }$this->log('exclude', 'OK', count($rows).' products excluded from future searches in this category', $actor->id, ['categoryId' => $batch->categoryId]);

            return ['excluded' => array_column($rows, 'asin')];
        });
    }

    public function unexclude(string $id): array
    {
        $actor = $this->actor();
        AmazonExclusion::findOrFail($id)->delete();
        $this->log('exclude', 'OK', 'Excluded ASIN restored to search eligibility', $actor->id);

        return ['ok' => true];
    }

    public function sync(array $ids): array
    {
        $actor = $this->actor();
        Validator::make(['ids' => $ids], ['ids' => 'required|array|min:1|max:10', 'ids.*' => 'required|string|max:200'])->validate();
        $products = Product::whereIn('id', $ids)->whereNotNull('amazonAsin')->with(['categories' => fn ($q) => $q->orderByDesc('primary')])->get();
        if ($products->count() !== count(array_unique($ids))) {
            $this->fail('Choose existing Amazon imports');
        }$mock = config('amazon.mock') === true;
        if ($products->contains(fn ($p) => $p->amazonMarketplace !== config('amazon.marketplace') || ($p->source === 'AMAZON_MOCK') !== $mock)) {
            $this->fail('Sync mode and marketplace must match the imported products');
        }
        $limited = fn () => $this->log('rate_limit', 'WARN', 'Creators API sync was rate limited', $actor->id);
        $response = $mock ? ['items' => [], 'partialErrors' => 0] : $this->client->get($products->pluck('amazonAsin')->all(), $limited);
        $synced = 0;
        foreach ($products as $product) {
            $category = $product->categories->first();
            if (! $category) {
                continue;
            }$rule = $this->rule($category->categoryId);
            $item = collect($mock ? $this->policy->mockItems($rule) : $response['items'])->firstWhere('asin', $product->amazonAsin);
            if (! $item) {
                $product->forceFill(['amazonSyncStatus' => 'UNAVAILABLE'])->save();
                $this->log('sync', 'WARN', 'Product not returned by Creators API; no data fabricated', $actor->id, ['asin' => $product->amazonAsin]);

                continue;
            }$p = $this->policy->commission([$item], $rule, $mock)[0];
            DB::transaction(function () use ($product, $p, $rule) {
                $current = Product::lockForUpdate()->findOrFail($product->id);
                $fields = array_values(array_intersect(is_array($current->amazonManagedFields) ? $current->amazonManagedFields : [], $rule['syncFields']));
                $patch = $this->policy->syncPatch($p, $fields);
                if (count($fields) < 4 && $current->amazonExpiresAt) {
                    $patch['amazonExpiresAt'] = $current->amazonExpiresAt;
                }if ($current->amazonTitleManaged) {
                    $patch['title'] = $p['title'];
                }if (in_array('brand', $fields, true)) {
                    $patch['brandId'] = $this->brand($p['brand']);
                }$current->forceFill($patch)->save();
                if (in_array('images', $fields, true)) {
                    ProductImage::where('productId', $current->id)->delete();
                    $this->images($current, $p);
                }
            });
            $synced++;
            $this->log('sync', 'OK', 'Amazon-managed fields synced; editorial and SEO fields preserved', $actor->id, ['asin' => $p['asin'], 'marketplace' => $p['marketplace']]);
        }if ($response['partialErrors']) {
            $this->log('api_error', 'WARN', 'Creators API sync returned partial item errors', $actor->id);
        }

        return compact('synced');
    }

    private function images(Product $product, array $item): void
    {
        foreach ($item['images'] as $order => $url) {
            $image = new ProductImage;
            $image->forceFill(['productId' => $product->id, 'url' => $url, 'alt' => $item['title'], 'order' => $order])->save();
        }
    }

    private function slug(string $text, int $max = 150): string
    {
        return substr(trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($text)), '-'), 0, $max);
    }

    private function brand(?string $name): ?string
    {
        if (! $name) {
            return null;
        }$slug = $this->slug($name) ?: 'amazon-brand';
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['petsmartinn:amazon:brand:'.$slug]);
        $record = Brand::where('slug', $slug)->first();
        if (! $record) {
            $record = new Brand;
            $record->forceFill(['name' => $name, 'slug' => $slug, 'status' => 'DRAFT'])->save();
        }

        return $record->id;
    }

    public function finder(array $input): array
    {
        foreach (['minPrice', 'maxPrice', 'minRating', 'minReviews', 'minOpportunity'] as $key) {
            if (! array_key_exists($key, $input)) {
                continue;
            }$v = $input[$key];
            if ($v === null || is_string($v) && trim($v) === '') {
                unset($input[$key]);
            } elseif (is_string($v) && preg_match('/^(?:\d+(?:\.\d*)?|\.\d+)$/D', trim($v))) {
                $input[$key] = (float) $v;
            }
        }
        $query = Validator::make($input, ['categoryId' => 'required|string|max:200', 'keywords' => 'sometimes|string|max:300', 'minPrice' => 'sometimes|numeric|min:0|max:99999999', 'maxPrice' => 'sometimes|numeric|min:0|max:99999999', 'minRating' => 'sometimes|numeric|min:0|max:5', 'minReviews' => 'sometimes|integer|min:0|max:2147483647', 'minOpportunity' => 'sometimes|numeric|min:0|max:100', 'maxResults' => 'sometimes|integer|min:1|max:100', 'onlyExact' => 'sometimes|boolean', 'allowFallback' => 'sometimes|boolean', 'sort' => ['sometimes', Rule::in(['expected', 'commission', 'rate', 'rating', 'reviews', 'price'])]])->validate();
        if (isset($query['minPrice'],$query['maxPrice']) && $query['minPrice'] > $query['maxPrice']) {
            $this->fail('Minimum price must not exceed maximum price');
        }$query['keywords'] = trim($query['keywords'] ?? '');

        return array_replace(['keywords' => '', 'maxResults' => 20, 'onlyExact' => true, 'allowFallback' => true, 'sort' => 'expected'], $query);
    }

    public function saveRule(array $input): array
    {
        $actor = $this->actor(true);
        $value = Validator::make($input, ['categoryId' => 'required|string|max:200', 'searchIndex' => 'required|string|regex:/^[A-Za-z][A-Za-z0-9]{0,60}$/D', 'browseNodeId' => 'sometimes|nullable|string|regex:/^[1-9]\d{0,18}$/D', 'exactTerms' => 'required|array|min:1|max:30', 'exactTerms.*' => 'required|string|max:120', 'excludedTerms' => 'present|array|max:30', 'excludedTerms.*' => 'required|string|max:120', 'fallbacks' => 'present|array|max:4', 'fallbacks.*.label' => 'required|string|min:2|max:100', 'fallbacks.*.terms' => 'required|array|min:1|max:30', 'fallbacks.*.terms.*' => 'required|string|max:120', 'fallbacks.*.browseNodeId' => 'sometimes|nullable|string|regex:/^[1-9]\d{0,18}$/D', 'fallbacks.*.destinationCategoryId' => 'sometimes|nullable|string|max:200', 'commissionRate' => 'present|nullable|numeric|min:0|max:1', 'commissionSource' => 'present|nullable|string|max:4096', 'commissionVerifiedAt' => 'present|nullable|date', 'commissionValidUntil' => 'present|nullable|date', 'syncFields' => 'present|array|max:4', 'syncFields.*' => ['required', Rule::in(['price', 'availability', 'images', 'brand'])]])->validate();
        $this->rule($value['categoryId']);
        foreach ($value['fallbacks'] as $f) {
            if (! empty($f['destinationCategoryId']) && ! Category::whereKey($f['destinationCategoryId'])->exists()) {
                $this->fail('Fallback destination category does not exist');
            }
        }
        if ($value['commissionRate'] !== null && (! $value['commissionSource'] || ! $value['commissionVerifiedAt'] || ! $value['commissionValidUntil'])) {
            $this->fail('A commission rate requires its source URL, verification date, and expiry date.');
        }if ($value['commissionSource'] && ! app(ContentBlocks::class)->safeUrl($value['commissionSource'])) {
            $this->fail('Commission evidence requires a safe HTTPS reference.');
        }if ($value['commissionVerifiedAt'] && strtotime($value['commissionVerifiedAt']) > time()) {
            $this->fail('Verification date cannot be in the future.');
        }if ($value['commissionVerifiedAt'] && $value['commissionValidUntil'] && strtotime($value['commissionValidUntil']) <= strtotime($value['commissionVerifiedAt'])) {
            $this->fail('Commission expiry must follow verification.');
        }

        return DB::transaction(function () use ($value, $actor) {
            $rule = AmazonImportRule::where('categoryId', $value['categoryId'])->where('marketplace', config('amazon.marketplace'))->lockForUpdate()->first() ?? new AmazonImportRule;
            $rule->forceFill([...$value, 'marketplace' => config('amazon.marketplace')])->save();
            $this->log('rules', 'OK', 'Category-specific import rule saved', $actor->id, ['categoryId' => $value['categoryId'], 'marketplace' => config('amazon.marketplace')]);

            return ['id' => $rule->id];
        });
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['amazon' => $message]);
    }
}
