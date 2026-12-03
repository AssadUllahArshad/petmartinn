<?php

namespace App\Livewire\Admin;

use App\Domain\Admin\RecordService;
use App\Domain\Admin\RecordSnapshot;
use App\Domain\Admin\ResourceRegistry;
use App\Domain\Admin\SiteSettings;
use App\Domain\Editorial\ClusterWorkspace;
use App\Domain\Editorial\ContentBlocks;
use App\Domain\Evidence\CanonicalProductTruth;
use App\Domain\Evidence\EvidenceService;
use App\Domain\Media\MediaService;
use App\Domain\Seo\ContentPath;
use App\Models\Category;
use App\Models\Content;
use App\Models\Media;
use App\Models\Product;
use Illuminate\Contracts\View\View;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

class RecordEditor extends Component
{
    use WithFileUploads;

    public $siteIconUpload;

    #[Locked]
    public string $resource;

    #[Locked]
    public ?string $recordId = null;

    #[Locked]
    public ?string $version = null;

    public array $form = [];

    public array $json = [];

    public array $blocks = [];

    public array $collections = [];

    public array $structured = [];

    #[Locked]
    public array $structuredOriginal = [];

    public array $homeSections = [];

    #[Locked]
    public array $homeSectionsOriginal = [];

    public string $socialProfilesJson = '{}';

    #[Locked]
    public string $socialProfilesOriginal = '{}';

    public bool $allowMissingAffiliateLinks = false;

    public string $message = '';

    public string $tab = 'Details';

    public function mount(string $resource, ?string $id = null): void
    {
        $registry = app(ResourceRegistry::class);
        $registry->authorize($resource);
        $this->resource = $resource;
        $this->recordId = $id === 'new' ? null : $id;
        if (in_array($resource, ['settings', 'homepage'], true)) {
            $this->recordId = 'site';
        }
        $this->load();
        if (in_array(request()->query('tab'), ['Details', 'Content', 'Relationships', 'SEO', 'Research', 'Media'], true)) {
            $this->tab = request()->query('tab');
        }
    }

    private function load(): void
    {
        $registry = app(ResourceRegistry::class);
        $record = $this->recordId ? $registry->query($this->resource)->findOrFail($this->recordId) : $registry->model($this->resource);
        $data = $record->exists ? app(RecordSnapshot::class)->capture($this->resource, $record) : $record->attributesToArray();
        $this->version = $record->getRawOriginal('updatedAt');
        $properties = $this->properties();
        $modelMap = json_decode(file_get_contents(database_path('schema/model-map.json')), true);
        $fields = collect($modelMap[$record->getTable()]['fields'])->keyBy('name');
        $this->form = [];
        $this->json = [];
        foreach ($properties as $key => $definition) {
            $type = $fields[$key]['type'] ?? null;
            $value = $data[$key] ?? $definition['default'] ?? null;
            if (in_array($key, ['faqs', 'sources', 'gallery'], true)) {
                $this->collections[$key] = json_decode(json_encode($value ?? []), true);

                continue;
            }
            if ($key === 'blocks') {
                $this->blocks = array_map(fn ($block) => (array) $block, $value ?? []);

                continue;
            }
            if ($type === 'Json' || isset($definition['items']) && ($definition['items']['type'] ?? '') !== 'string' || in_array($key, ['gallery', 'faqs', 'sources'], true)) {
                $this->json[$key] = json_encode($value ?? (in_array($key, ['gallery', 'faqs', 'sources'], true) ? [] : new \stdClass), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
            } else {
                $this->form[$key] = $value ?? (($definition['type'] ?? '') === 'boolean' ? false : ((($definition['type'] ?? '') === 'array' || ($fields->get($key)['array'] ?? false)) ? [] : ''));
            }
        }
        if ($type = $registry->contentType($this->resource)) {
            $this->form['type'] = $type;
            $this->form['species'] = $data['species'] ?? 'dogs';
        }
        if (! $record->exists && isset($properties['status'])) {
            $this->form['status'] = 'DRAFT';
        }
        $this->structured = [];
        $this->structuredOriginal = [];
        foreach (['seo', 'aeo', 'specialized'] as $group) {
            if (! isset($this->json[$group])) {
                continue;
            }
            $object = json_decode($this->json[$group]);
            $definitions = $group === 'specialized' ? array_fill_keys([...($registry->reference()['editorialFields'][$registry->contentType($this->resource)] ?? []), 'testingEvidence'], ['type' => 'string']) : ($registry->reference()['schemas'][$group.'Schema']['properties'] ?? []);
            foreach ($definitions as $key => $definition) {
                if (isset($definition['items']) && ($definition['items']['type'] ?? '') !== 'string') {
                    continue;
                }
                $value = data_get($object, $key, match ($definition['type'] ?? 'string') {
                    'boolean' => false,'array' => [],default => ''
                });
                if (is_object($value) || is_array($value) && collect($value)->contains(fn ($item) => ! is_string($item))) {
                    continue;
                }
                $this->structured[$group][$key] = $value;
            }
            $this->structuredOriginal[$group] = $this->structured[$group] ?? [];
        }
        if (in_array($this->resource, [...ResourceRegistry::WORKSPACES, ...array_keys(ResourceRegistry::EVIDENCE)], true)) {
            $this->form = isset(ResourceRegistry::EVIDENCE[$this->resource]) ? app(EvidenceService::class)->form($this->resource, $record) : ['title' => $data['title'] ?? '', 'data' => (array) ($data['data'] ?? [])];
            foreach ($registry->reference()['workspaceFields'][$this->resource] as $field) {
                $this->form['data'][$field['key']] ??= $field['options'][0] ?? '';
            }
        }
        if (in_array($this->resource, ['settings', 'homepage'], true)) {
            $this->json = ['value' => json_encode($record->value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
            $reference = app(SiteSettings::class)->reference();
            $keys = $this->resource === 'homepage' ? SiteSettings::HOME : SiteSettings::GENERAL;
            foreach ($keys as $key => $label) {
                $this->structured['value'][$key] = data_get($record->value, $key, $reference['defaultSettings'][$key] ?? '');
            }
            $this->structuredOriginal['value'] = $this->structured['value'];
            $this->homeSections = collect(data_get($record->value, 'homepageSections', $reference['defaultHomeSections']))->map(fn ($section) => ['id' => data_get($section, 'id'), 'title' => data_get($section, 'title', ''), 'enabled' => data_get($section, 'enabled', false), 'contentIds' => data_get($section, 'contentIds', []), 'categoryIds' => data_get($section, 'categoryIds', [])])->all();
            $this->homeSectionsOriginal = $this->homeSections;
            $this->socialProfilesJson = json_encode(data_get($record->value, 'socialProfiles', new \stdClass), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $this->socialProfilesOriginal = $this->socialProfilesJson;

        }
    }

    public function uploadSiteIcon(): void
    {
        Gate::authorize('owner');
        abort_unless($this->resource === 'settings', 404);
        $this->validate(['siteIconUpload' => 'required|image|mimes:png,jpg,jpeg,webp|max:5120|dimensions:ratio=1,min_width=512,min_height=512,max_width=2000,max_height=2000']);
        $media = app(MediaService::class)->upload($this->siteIconUpload, 'Site icon');
        $this->structured['value']['favicon'] = $media->url;
        $this->reset('siteIconUpload');
        $this->message = 'Site icon uploaded. Save changes to apply it across the website, admin and login.';
    }

    public function properties(): array
    {
        $registry = app(ResourceRegistry::class);
        if ($this->resource === 'users') {
            return ['name' => ['type' => 'string'], 'email' => ['type' => 'string'], 'password' => ['type' => 'string'], 'role' => ['enum' => ['OWNER', 'EDITOR']], 'active' => ['type' => 'boolean', 'default' => true]];
        }

        return $registry->schema($this->resource);
    }

    public function save(): void
    {
        app(ResourceRegistry::class)->authorize($this->resource);
        $patch = $this->form;
        foreach ($this->json as $key => $text) {
            try {
                $patch[$key] = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $this->addError($key, 'Enter valid structured JSON.');

                return;
            }
            if (in_array($key, ['gallery', 'faqs', 'sources'], true)) {
                $patch[$key] = array_map(fn ($value) => (array) $value, $patch[$key] ?? []);
            }
        }
        foreach ($this->structured as $group => $fields) {
            foreach ($fields as $key => $value) {
                if ($value !== ($this->structuredOriginal[$group][$key] ?? null)) {
                    if (in_array($key, ['searchVolume', 'keywordDifficulty', 'cpc'], true)) {
                        $value = $value === '' ? null : (is_numeric($value) ? (float) $value : $value);
                    }
                    $object = $patch[$group] ?? new \stdClass;
                    if (! is_object($object)) {
                        $this->addError($group, 'Enter a structured object.');

                        return;
                    }
                    $object->{$key} = $value;
                    $patch[$group] = $object;
                }
            }
        }
        if (in_array($this->resource, ['settings', 'homepage'], true)) {
            if (! is_object($patch['value'] ?? null)) {
                $this->addError('value', 'Settings must be an object.');

                return;
            }
            if ($this->socialProfilesJson !== $this->socialProfilesOriginal) {
                try {
                    $profiles = json_decode($this->socialProfilesJson, false, 512, JSON_THROW_ON_ERROR);
                    if (! $profiles instanceof \stdClass) {
                        throw new \JsonException;
                    }$patch['value']->socialProfiles = $profiles;
                } catch (\JsonException) {
                    $this->addError('socialProfiles', 'Social profiles must be a JSON object.');

                    return;
                }
            }
            if ($this->homeSections !== $this->homeSectionsOriginal) {
                $existing = collect($patch['value']->homepageSections ?? app(SiteSettings::class)->reference()['defaultHomeSections'])->keyBy(fn ($s) => data_get($s, 'id'));
                $patch['value']->homepageSections = array_map(function ($section) use ($existing) {
                    $base = (object) (array) $existing->get($section['id'], new \stdClass);
                    foreach (['id', 'title', 'enabled', 'contentIds', 'categoryIds'] as $key) {
                        $base->{$key} = $section[$key] ?? null;
                    }

                    return $base;
                }, $this->homeSections);
            }
        }
        foreach ($this->collections as $key => $rows) {
            $patch[$key] = $rows;
        }
        foreach ($patch as $key => $value) {
            if ($value === '' && ($this->nullable($this->properties()[$key] ?? []) || in_array($key, ['brandId', 'authorId', 'reviewerId', 'clusterId', 'parentId', 'pillarId', 'price', 'oldPrice', 'rating', 'reviewCount'], true))) {
                $patch[$key] = null;
            }
        }
        if ($this->resource === 'users' && empty($patch['password']) && $this->recordId) {
            unset($patch['password']);
        }
        if (app(ResourceRegistry::class)->contentType($this->resource)) {
            $patch['blocks'] = $this->blocks;
        }
        $patch['expectedUpdatedAt'] = $this->version;
        $patch['allowMissingAffiliateLinks'] = $this->allowMissingAffiliateLinks;
        try {
            $record = app(RecordService::class)->save($this->resource, $this->recordId, $patch);
            $this->recordId = $record->getKey();
            $this->load();
            $this->message = 'Saved.';
        } catch (QueryException) {
            $this->addError('record', 'Could not save. Check unique fields and relationship constraints.');
        }
    }

    public function addBlock(string $type): void
    {
        abort_unless(in_array($type, ContentBlocks::TYPES, true), 400);
        $this->blocks[] = ['type' => $type, ...match ($type) {
            'list' => ['items' => []], 'table' => ['rows' => []], 'comparison' => ['productIds' => [], 'comparisonValues' => ''], 'image' => ['url' => '', 'alt' => ''], 'product' => ['productId' => '', 'label' => '', 'text' => '', 'quickVerdict' => '', 'pros' => [], 'cons' => [], 'bestFor' => '', 'cta' => '', 'trackingLabel' => ''], 'link' => ['url' => '', 'text' => '', 'linkRelationship' => 'EDITORIAL'], default => ['text' => '']
        }];
    }

    public function removeBlock(int $index): void
    {
        unset($this->blocks[$index]);
        $this->blocks = array_values($this->blocks);
    }

    public function moveBlock(int $index, int $direction): void
    {
        $other = $index + ($direction < 0 ? -1 : 1);
        if (isset($this->blocks[$index], $this->blocks[$other])) {
            [$this->blocks[$index], $this->blocks[$other]] = [$this->blocks[$other], $this->blocks[$index]];
        }
    }

    public function moveHomeSection(int $index, int $direction): void
    {
        app(ResourceRegistry::class)->authorize($this->resource);
        abort_unless($this->resource === 'homepage' && in_array($direction, [-1, 1], true), 400);
        $other = $index + $direction;
        if (isset($this->homeSections[$index],$this->homeSections[$other])) {
            [$this->homeSections[$index],$this->homeSections[$other]] = [$this->homeSections[$other], $this->homeSections[$index]];
        }
    }

    public function removeStructuredItem(string $group, string $key, int $index): void
    {
        app(ResourceRegistry::class)->authorize($this->resource);
        abort_unless(isset($this->structured[$group][$key]) && is_array($this->structured[$group][$key]) && isset($this->structured[$group][$key][$index]), 400);
        array_splice($this->structured[$group][$key], $index, 1);
    }

    public function appendStructuredItem(string $group, string $key): void
    {
        abort_unless(isset($this->structured[$group][$key]) && is_array($this->structured[$group][$key]), 400);
        $this->structured[$group][$key][] = '';
    }

    public function appendItem(string $key): void
    {
        abort_unless(array_key_exists($key, $this->properties()) && isset($this->form[$key]) && is_array($this->form[$key]), 400);
        $this->form[$key][] = '';
    }

    public function appendBlockItem(int $index, string $key, ?int $row = null): void
    {
        abort_unless(isset($this->blocks[$index]) && in_array($key, ['items', 'pros', 'cons', 'rows'], true), 400);
        if ($key === 'rows') {
            if ($row !== null) {
                abort_unless(isset($this->blocks[$index]['rows'][$row]), 400);
                $this->blocks[$index]['rows'][$row][] = '';
            } else {
                $this->blocks[$index]['rows'][] = [''];
            }
        } else {
            $this->blocks[$index][$key][] = '';
        }
    }

    public function appendCollection(string $key): void
    {
        abort_unless(in_array($key, ['faqs', 'sources', 'gallery'], true), 400);
        $this->collections[$key][] = match ($key) {
            'faqs' => ['question' => '', 'answer' => ''], 'sources' => ['title' => '', 'url' => ''], 'gallery' => ['url' => '', 'alt' => '']
        };
    }

    public function removeCollection(string $key, int $index): void
    {
        abort_unless(in_array($key, ['faqs', 'sources', 'gallery'], true), 400);
        unset($this->collections[$key][$index]);
        $this->collections[$key] = array_values($this->collections[$key]);
    }

    public function options(string $key): array
    {
        $map = ['brandId' => 'Brand', 'categoryIds' => 'Category', 'parentId' => $this->resource === 'page-manifest' ? 'PageManifest' : ($this->resource === 'navigation' ? 'NavigationItem' : 'Category'), 'defaultAuthorId' => 'Author', 'authorId' => 'Author', 'reviewerId' => 'Author', 'productIds' => 'Product', 'relatedProductIds' => 'Product', 'productId' => 'Product', 'entityId' => 'Product', 'comparisonEntityId' => 'Product', 'sourceId' => 'EvidenceSource', 'useCaseId' => 'UseCase', 'pageId' => 'PageManifest', 'comparedPageId' => 'PageManifest', 'contentId' => 'Content', 'articleId' => 'Content', 'fromId' => $this->resource === 'evidence-relations' ? 'Product' : 'Content', 'toId' => $this->resource === 'evidence-relations' ? 'Product' : 'Content', 'relatedContentIds' => 'Content', 'articleIds' => 'Content', 'clusterId' => 'ContentCluster', 'pillarId' => 'Content'];
        if (! isset($map[$key])) {
            return [];
        }
        $table = $map[$key];
        $column = in_array($table, ['Brand', 'Category', 'Author', 'ContentCluster', 'UseCase'], true) ? 'name' : ($table === 'NavigationItem' ? 'label' : 'title');

        return DB::table($table)->select('id', $column)->orderBy($column)->get()->mapWithKeys(fn ($row) => [$row->id => $row->{$column}])->all();
    }

    public function nullable(array $definition): bool
    {
        return in_array('null', (array) ($definition['type'] ?? []), true) || collect($definition['anyOf'] ?? [])->contains(fn ($d) => ($d['type'] ?? '') === 'null');
    }

    public function selectSuggestedLink(string $id): void
    {
        $registry = app(ResourceRegistry::class);
        $registry->authorize($this->resource);
        abort_unless($registry->contentType($this->resource), 404);
        $planning = app(ClusterWorkspace::class)->editor($this->resource, $this->recordId, $this->form);
        $suggestion = collect($planning['suggestions'])->first(fn ($row) => $row['article']['id'] === $id);
        abort_unless($suggestion, 400);
        if (in_array($id, $this->form['relatedContentIds'] ?? [], true)) {
            return;
        }
        $this->form['relatedContentIds'][] = $id;
        $this->blocks[] = ['type' => 'link', 'text' => $suggestion['article']['title'], 'url' => app(ContentPath::class)->path($suggestion['article']), 'linkRelationship' => 'EDITORIAL'];
    }

    public function render(): View
    {
        app(ResourceRegistry::class)->authorize($this->resource);

        $clusterPlanning = in_array($this->tab, ['Research', 'Relationships'], true)
            ? app(ClusterWorkspace::class)->editor($this->resource, $this->recordId, $this->form)
            : ['progress' => null, 'suggestions' => []];

        return view('livewire.admin.record-editor', ['clusterPlanning' => $clusterPlanning, 'homeContent' => $this->resource === 'homepage' ? Content::where('status', 'PUBLISHED')->get(['id', 'title', 'type', 'species']) : collect(), 'siteCategories' => $this->resource === 'homepage' ? Category::orderBy('name')->get(['id', 'name', 'path']) : collect(), 'siteMedia' => in_array($this->resource, ['homepage', 'settings'], true) ? Media::orderBy('filename')->get(['url', 'filename', 'alt', 'width', 'height']) : collect(), 'properties' => $this->properties(), 'registry' => app(ResourceRegistry::class), 'workflowProduct' => $this->resource === 'products' && $this->recordId ? Product::with(['brand', 'categories.category', 'recommendations.content.manifest', 'verifiedSpecs'])->find($this->recordId) : null, 'truth' => $this->resource === 'products' && $this->recordId ? app(CanonicalProductTruth::class)->get($this->recordId) : null]);
    }
}
