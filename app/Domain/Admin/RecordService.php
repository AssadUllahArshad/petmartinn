<?php

namespace App\Domain\Admin;

use App\Domain\Editorial\ContentBlocks;
use App\Domain\Editorial\PublicationGuard;
use App\Domain\Evidence\EvidenceService;
use App\Domain\Database\MySqlNamedLock;
use App\Domain\Seo\ContentPath;
use App\Domain\Seo\RedirectPolicy;
use App\Models\AdminUser;
use App\Models\AuditLog;
use App\Models\Content;
use App\Models\EditorialRecord;
use App\Models\LegacyModel;
use App\Models\Product;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class RecordService
{
    public function __construct(private ResourceRegistry $registry, private ResourceValidator $validator, private RecordSnapshot $snapshots, private PublicationGuard $publication, private ContentBlocks $blocks, private MySqlNamedLock $locks) {}

    public function save(string $resource, ?string $id, array $patch): LegacyModel
    {
        $this->registry->authorize($resource);

        $save = fn (): LegacyModel => DB::transaction(function () use ($resource, $id, $patch) {
            $record = $id ? $this->registry->query($resource)->lockForUpdate()->findOrFail($id) : $this->registry->model($resource);
            $actor = AdminUser::findOrFail(Auth::id());
            Gate::forUser($actor)->authorize(in_array($resource, ['users', 'settings', 'homepage', 'redirects'], true) ? 'owner' : 'editor');
            abort_unless($actor->active, 403);
            $before = $record->exists ? $this->snapshots->capture($resource, $record) : [];
            if ($record->exists && $record->getUpdatedAtColumn() && ! $this->versionMatches($patch['expectedUpdatedAt'] ?? null, $record)) {
                abort(409, 'This record changed after you opened it. Reload before saving.');
            }
            if (isset(ResourceRegistry::EVIDENCE[$resource])) {
                $result = app(EvidenceService::class)->save($resource, $record, $patch, $actor);
                $this->audit($actor, $id ? 'updated' : 'created', $resource, $result->getKey());

                return $result->fresh();
            }
            if (in_array($resource, ['settings', 'homepage'], true)) {
                return $this->settings($record, $patch, $actor, $resource);
            }
            if (in_array($resource, ResourceRegistry::WORKSPACES, true)) {
                return $this->workspace($resource, $record, $patch, $actor);
            }
            $patch = $this->validator->validate($resource, $patch, ! $record->exists);
            if ($type = $this->registry->contentType($resource)) {
                if (isset($patch['type']) && $patch['type'] !== $type) {
                    $this->fail('type', 'Content type mismatch.');
                } $patch['type'] = $type;
            }
            $data = array_replace($before, $patch);
            if (! $record->exists && $record instanceof Product) {
                $patch['affiliateUrl'] ??= '';
                $data['affiliateUrl'] ??= '';
            }
            if (! $record->exists && ($record instanceof Content || $record instanceof Product)) {
                $data['status'] ??= 'DRAFT';
            }
            if ($record instanceof Content && isset($patch['blocks'])) {
                $data['productIds'] = array_values(array_unique([...($data['productIds'] ?? []), ...$this->blocks->productIds($patch['blocks'])]));
            }
            $this->validateReferences($resource, $record, $data);
            $this->publication->check($resource, $record, $data, $before, $actor);
            if ($resource === 'users') {
                if ($record->id === $actor->id && (empty($data['active']) || $data['role'] !== 'OWNER')) {
                    $this->fail('role', 'You cannot disable or demote your own owner account.');
                }
                if (isset($patch['password'])) {
                    $patch['passwordHash'] = password_hash($patch['password'], PASSWORD_BCRYPT, ['cost' => 12]);
                }
                if (isset($patch['email'])) {
                    $patch['email'] = mb_strtolower($patch['email']);
                }
                unset($patch['password']);
            }
            if ($record instanceof Content && $record->exists) {
                $revision = new EditorialRecord;
                $revision->forceFill(['kind' => 'article-revisions', 'title' => $record->title, 'data' => (object) ['contentId' => $record->id, 'editedBy' => $actor->id, 'reason' => 'Before authenticated CMS edit', 'capturedAt' => now()->toISOString(), 'snapshot' => $before]])->save();
            }
            $columns = array_column(json_decode(file_get_contents(database_path('schema/model-map.json')), true)[$record->getTable()]['fields'], 'name');
            $writable = Arr::except(Arr::only($patch, $columns), ['id', 'key', 'createdAt', 'updatedAt', 'publishedAt', 'source', 'type']);
            if ($record instanceof Content) {
                $writable['type'] = $data['type'];
            }
            if ($record instanceof Content || $record instanceof Product) {
                $writable['publishedAt'] = ($data['status'] ?? 'DRAFT') === 'PUBLISHED' ? ($record->publishedAt ?? now()) : null;
            }
            if ($record instanceof Product && $record->amazonTitleManaged && isset($patch['title']) && $patch['title'] !== $record->title) {
                $writable['amazonTitleManaged'] = false;
            }
            $record->forceFill($writable)->save();
            $this->relationships($record, $data, $patch, $before);
            if ($resource === 'clusters') {
                $this->cluster($record, $data, $patch);
            }
            $this->audit($actor, $id ? 'updated' : 'created', $resource, $record->getKey());
            if (! empty($patch['allowMissingAffiliateLinks'])) {
                $this->audit($actor, 'publication_override_missing_links', $resource, $record->getKey());
            }

            return $record->fresh();
        }, 3);

        return $resource === 'redirects'
            ? $this->locks->synchronized('seo:redirect-governance', $save)
            : $save();
    }

    public function delete(string $resource, string $id): void
    {
        $this->registry->authorize($resource);
        abort_if(in_array($resource, ['users', 'settings', 'homepage', ...ResourceRegistry::WORKSPACES, ...array_keys(ResourceRegistry::EVIDENCE)], true), 405);
        $delete = fn () => DB::transaction(function () use ($resource, $id) {
            $record = $this->registry->query($resource)->lockForUpdate()->findOrFail($id);
            $record->delete();
            $this->audit(AdminUser::findOrFail(Auth::id()), 'deleted', $resource, $id);
        }, 3);

        if ($resource === 'redirects') {
            $this->locks->synchronized('seo:redirect-governance', $delete);

            return;
        }

        $delete();
    }

    private function versionMatches(mixed $expected, LegacyModel $record): bool
    {
        try {
            return is_string($expected) && (new \DateTimeImmutable($expected))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v') === $record->updatedAt->utc()->format('Y-m-d H:i:s.v');
        } catch (\Throwable) {
            return false;
        }
    }

    private function validateReferences(string $resource, LegacyModel $record, array $data): void
    {
        foreach (['categoryIds' => 'Category', 'productIds' => 'Product', 'relatedProductIds' => 'Product', 'relatedContentIds' => 'Content', 'articleIds' => 'Content'] as $field => $table) {
            if (isset($data[$field])) {
                $ids = array_values(array_unique($data[$field]));
                if (DB::table($table)->whereIn('id', $ids)->count() !== count($ids)) {
                    $this->fail($field, 'A selected relationship does not exist.');
                }
            }
        }
        foreach (['brandId' => 'Brand', 'authorId' => 'Author', 'reviewerId' => 'Author', 'clusterId' => 'ContentCluster', 'pillarId' => 'Content'] as $field => $table) {
            if (! empty($data[$field]) && ! DB::table($table)->where('id', $data[$field])->exists()) {
                $this->fail($field, 'The selected record does not exist.');
            }
        }
        if (in_array($resource, ['categories', 'navigation'], true)) {
            $parent = $data['parentId'] ?? null;
            $seen = [];
            while ($parent) {
                if ($parent === $record->id || in_array($parent, $seen, true)) {
                    $this->fail('parentId', 'Hierarchy cannot contain a cycle.');
                }
                $seen[] = $parent;
                $row = DB::table($record->getTable())->where('id', $parent)->first();
                if (! $row) {
                    $this->fail('parentId', 'Parent does not exist.');
                }
                $parent = $row->parentId;
            }
        }
        if ($resource === 'categories') {
            foreach (['admin', 'api', 'go', 'product', 'brands', 'search', 'best', 'reviews', 'compare', 'alternatives', 'guides', 'advice', 'buying-guides', 'dog-breeds', 'cat-breeds', 'pet-health', 'blog'] as $prefix) {
                if (preg_match('~^/'.preg_quote($prefix, '~').'(?:/|$)~', $data['path'] ?? '')) {
                    $this->fail('path', 'That path belongs to another content area.');
                }
            }
        }
    }

    private function relationships(LegacyModel $record, array $data, array $patch, array $before): void
    {
        if ($record instanceof Product) {
            $this->join('ProductCategory', 'productId', $record->id, 'categoryId', $data['categoryIds'] ?? [], isset($patch['categoryIds']), fn ($id, $i) => ['primary' => $i === 0]);
            $this->join('ProductRelation', 'fromId', $record->id, 'toId', $data['relatedProductIds'] ?? [], isset($patch['relatedProductIds']));
            if (isset($patch['gallery'])) {
                $this->children('ProductImage', 'productId', $record->id, $patch['gallery'], ['url', 'alt'], true);
            }
        }
        if ($record instanceof Content) {
            if (isset($patch['sources'])) {
                $this->children('SourceReference', 'contentId', $record->id, $patch['sources'], ['title', 'url', 'accessedAt'], false);
            }
            if (isset($patch['faqs'])) {
                $this->children('FAQItem', 'contentId', $record->id, $patch['faqs'], ['question', 'answer'], true);
            }
            $this->join('ContentCategory', 'contentId', $record->id, 'categoryId', $data['categoryIds'] ?? [], isset($patch['categoryIds']));
            $this->join('RelatedContent', 'fromId', $record->id, 'toId', $data['relatedContentIds'] ?? [], isset($patch['relatedContentIds']));
            $this->join('ContentProduct', 'contentId', $record->id, 'productId', $data['productIds'] ?? [], ($this->publication->canonical($data['productIds'] ?? []) !== $this->publication->canonical($before['productIds'] ?? []) || $this->publication->canonical($data['blocks'] ?? []) !== $this->publication->canonical($before['blocks'] ?? [])), function ($id, $order) use ($data) {
                $block = collect($data['blocks'] ?? [])->first(fn ($block) => data_get($block, 'type') === 'product' && data_get($block, 'productId') === $id);

                return ['order' => $order, 'label' => data_get($block, 'label', ''), 'reason' => data_get($block, 'text', '')];
            });
        }
    }

    private function join(string $table, string $foreign, string $id, string $related, array $ids, bool $change, ?callable $extra = null): void
    {
        if (! $change) {
            return;
        }
        $ids = array_values(array_unique(array_filter($ids, fn ($target) => $target !== $id)));
        DB::table($table)->where($foreign, $id)->whereNotIn($related, $ids)->delete();
        foreach ($ids as $order => $target) {
            DB::table($table)->updateOrInsert([$foreign => $id, $related => $target], $extra ? $extra($target, $order) : []);
        }
    }

    private function children(string $table, string $foreign, string $id, array $rows, array $fields, bool $ordered): void
    {
        $existing = DB::table($table)->where($foreign, $id)->get()->keyBy('id');
        $keep = [];
        foreach ($rows as $order => $input) {
            $input = (array) $input;
            $childId = $input['id'] ?? null;
            if ($childId && ! $existing->has($childId)) {
                $this->fail($table, 'A child record belongs to a different parent or no longer exists.');
            }
            foreach ($fields as $field) {
                if (in_array($field, ['title', 'url', 'question', 'answer'], true) && (! is_string($input[$field] ?? null) || $input[$field] === '')) {
                    $this->fail($table, 'Complete the required child fields.');
                }
            }
            if (isset($input['url']) && ! $this->blocks->safeUrl($input['url'], $table === 'ProductImage')) {
                $this->fail($table, 'Enter a safe source/image URL.');
            }
            $values = Arr::only($input, $fields);
            if (! $childId) {
                $match = $existing->first(function ($old) use ($values) {
                    foreach ($values as $key => $value) {
                        if ($old->{$key} !== $value) {
                            return false;
                        }
                    }

                    return true;
                });
                $childId = $match->id ?? 'c'.bin2hex(random_bytes(12));
            }
            $keep[] = $childId;
            if ($ordered) {
                $values['order'] = $order;
            }
            DB::table($table)->updateOrInsert(['id' => $childId, $foreign => $id], $values);
        }
        DB::table($table)->where($foreign, $id)->whereNotIn('id', $keep)->delete();
    }

    private function cluster(LegacyModel $record, array $data, array $patch): void
    {
        if (($data['kind'] ?? '') === 'PRODUCT' && (! trim($data['demandEvidence'] ?? '') || collect(['meaningfulDemand', 'brandDemand', 'comparisonDemand', 'reviewIntent', 'commercialUsefulness'])->contains(fn ($key) => data_get($data, 'qualification.'.$key) !== true))) {
            $this->fail('qualification', 'Product clusters require demand evidence and every intent check.');
        }
        if (isset($patch['articleIds']) || array_key_exists('pillarId', $patch)) {
            $ids = array_values(array_unique([...($data['articleIds'] ?? []), ...(! empty($data['pillarId']) ? [$data['pillarId']] : [])]));
            if (Content::whereIn('id', $ids)->whereNotNull('clusterId')->where('clusterId', '<>', $record->id)->exists()) {
                $this->fail('articleIds', 'An article already belongs to another cluster.');
            }
            Content::where('clusterId', $record->id)->whereNotIn('id', $ids)->update(['clusterId' => null]);
            Content::whereIn('id', $ids)->update(['clusterId' => $record->id]);
        }
        $this->join('ClusterProduct', 'clusterId', $record->id, 'productId', $data['productIds'] ?? [], isset($patch['productIds']));
        $this->join('ClusterCategory', 'clusterId', $record->id, 'categoryId', $data['categoryIds'] ?? [], isset($patch['categoryIds']));
    }

    private function settings(LegacyModel $record, array $patch, AdminUser $actor, string $resource): LegacyModel
    {
        $value = $patch['value'] ?? [];
        if (! is_object($value) && ! is_array($value)) {
            $this->fail('value', 'Settings must be a structured object.');
        }
        $merged = array_replace((array) ($record->value ?? new \stdClass), (array) $value);
        app(SiteSettings::class)->validate($merged);
        foreach (['heroButtonUrl', 'heroSecondaryUrl', 'methodLinkUrl'] as $key) {
            if (! empty($merged[$key]) && ! preg_match('~^/(?!/)~', $merged[$key])) {
                $this->fail('value', 'Homepage destinations must be internal paths.');
            }
        }
        foreach (['socialProfiles'] as $field) {
            foreach ((array) ($merged[$field] ?? []) as $url) {
                if (! $this->blocks->safeUrl($url)) {
                    $this->fail('value', 'Enter valid social profile URLs.');
                }
            }
        }
        $record->forceFill(['key' => 'site', 'value' => (object) $merged])->save();
        $this->audit($actor, 'updated', $resource, 'site');

        return $record->fresh();
    }

    private function workspace(string $resource, LegacyModel $record, array $patch, AdminUser $actor): LegacyModel
    {
        if (isset($patch['data']) && $patch['data'] instanceof \stdClass) {
            $patch['data'] = (array) $patch['data'];
        }
        Validator::make($patch, ['title' => 'required|string|min:2|max:240', 'data' => 'present|array'])->validate();
        $data = array_replace((array) ($record->data ?? []), $patch['data']);
        foreach ($this->registry->reference()['workspaceFields'][$resource] as $field) {
            $value = $data[$field['key']] ?? ($field['options'][0] ?? '');
            $data[$field['key']] = $value;
            if (! is_string($value) || strlen($value) > 100000 || isset($field['options']) && ! in_array($value, $field['options'], true) || ($field['kind'] ?? '') === 'url' && $value !== '' && ! $this->blocks->safeUrl($value)) {
                $this->fail('data.'.$field['key'], 'Invalid '.$field['label']);
            }
        }
        foreach (['articleId' => 'Content', 'productId' => 'Product'] as $field => $table) {
            if (! empty($data[$field]) && ! DB::table($table)->where('id', $data[$field])->exists()) {
                $this->fail($field, 'Referenced record does not exist.');
            }
        }
        if ($resource === 'keyword-research') {
            foreach (['volume', 'difficulty', 'cpc'] as $field) {
                if (($data[$field] ?? '') !== '' && (! is_numeric($data[$field]) || (float) $data[$field] < 0 || $field === 'difficulty' && (float) $data[$field] > 100 || empty($data['source']))) {
                    $this->fail('data', 'Valid keyword metrics require a source, market and date.');
                }
            }
        }
        if ($resource === 'internal-links') {
            $records = Content::whereIn('id', [$data['fromId'] ?? '', $data['toId'] ?? ''])->get();
            if ($records->count() !== 2) {
                $this->fail('data', 'Both distinct article IDs must exist.');
            }
            if (($data['status'] ?? '') === 'PUBLISHED' && ($records->contains(fn ($article) => $article->status !== 'PUBLISHED') || ! DB::table('RelatedContent')->where('fromId', $data['fromId'])->where('toId', $data['toId'])->exists() && ! collect($records->firstWhere('id', $data['fromId'])->blocks)->contains(fn ($b) => data_get($b, 'type') === 'link' && data_get($b, 'url') === app(ContentPath::class)->path($records->firstWhere('id', $data['toId']))))) {
                $this->fail('data', 'Publish the contextual link in the source article before marking it Published.');
            }
        }
        if ($resource === 'redirects') {
            app(RedirectPolicy::class)->validate($data, $record->exists ? $record->id : null);
        }
        $record->forceFill(['kind' => $resource, 'title' => $patch['title'], 'data' => (object) $data])->save();
        $this->audit($actor, $record->wasRecentlyCreated ? 'created' : 'updated', $resource, $record->id);

        return $record->fresh();
    }

    private function audit(AdminUser $actor, string $action, string $resource, string $id): void
    {
        $audit = new AuditLog;
        $audit->forceFill(['adminId' => $actor->id, 'action' => $action, 'entity' => $resource, 'entityId' => $id])->save();
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
