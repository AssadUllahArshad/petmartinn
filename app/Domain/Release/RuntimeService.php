<?php

namespace App\Domain\Release;

use App\Models\AdminUser;
use App\Models\AuditLog;
use App\Models\EditorialRecord;
use App\Models\SiteSetting;

class RuntimeService
{
    public function __construct(private ReleasePolicy $policy, private ProjectionService $projection, private MetadataPolicy $metadata) {}

    public function load(): array
    {
        $demo = (bool) data_get(SiteSetting::find('site')?->value, 'demoMode', true);
        $controls = $this->policy->releaseControls(config('release'), $demo);
        if (! $controls['enabled']) {
            return ['controls' => $controls, 'data' => null, 'rows' => []];
        }
        $data = $this->projection->load();
        $records = EditorialRecord::where('kind', 'public-release-approval')->get()->map(fn ($r) => ['data' => $r->data])->all();
        $audits = AuditLog::where('entity', 'PUBLIC_RELEASE')->whereIn('action', ['EDITOR_APPROVED', 'OWNER_APPROVED', 'QA_HTTP_200'])->get()->map(fn ($a) => ['id' => $a->id, 'entityId' => $a->entityId, 'action' => $a->action, 'detail' => $a->detail, 'adminId' => $a->adminId])->all();
        $admins = AdminUser::where('active', true)->get(['id', 'role'])->map(fn ($a) => ['id' => $a->id, 'role' => $a->role])->all();
        $redirects = EditorialRecord::where('kind', 'redirects')->where('data->status', 'ACTIVE')->get();
        $corpusHash = $this->projection->corpusHash($data);
        $rows = [];
        foreach ($this->policy->reference()['entries'] as $planned) {
            $content = collect($data['pages'])->firstWhere('id', $planned['id']);
            $entry = $this->metadata->projectedEntry($planned, $content);
            $hash = $this->projection->fingerprintFromCorpus($entry, $corpusHash, $controls['origin']);
            $available = str_starts_with($entry['id'], 'surface:') ? ($entry['type'] !== 'BRAND_PAGE' || collect($data['brands'])->contains(fn ($b) => '/brands/'.$b['slug'] === $entry['path'])) : $content !== null;
            $responsible = $content ? trim(data_get($content, 'author.name', '')) !== '' : str_starts_with($entry['id'], 'surface:');
            $approval = $this->policy->approvalEvidence($entry, $hash, $records, $audits, $admins, $available, $responsible, $redirects->contains(fn ($r) => data_get($r->data, 'from') === $entry['path']));
            $text = $content ? implode(' ', array_map(fn ($r) => $r['product']['title'].' '.(data_get($r, 'product.brand.name') ?? 'undefined'), $content['products'])) : '';
            $rows[] = ['entry' => $entry, 'state' => $this->policy->eligibility($entry, $controls, $approval), 'fingerprint' => $hash, 'text' => $text];
        }
        $paths = array_values(array_unique(array_map(fn ($r) => $r['entry']['path'], array_filter($rows, fn ($r) => $r['state']['released']))));
        $bindings = $this->policy->reference()['paths'];
        $pages = array_values(array_filter($data['pages'], fn ($p) => in_array($bindings[$p['id']] ?? null, $paths, true)));
        $products = array_values(array_filter($data['products'], fn ($p) => (data_get($p, 'research.fullContent.articleId') && collect($pages)->contains(fn ($c) => $c['id'] === data_get($p, 'research.fullContent.articleId'))) || in_array('/dogs/leashes', $paths, true) && data_get($p, 'research.fullContent.sourceState') === 'SOURCE_PARTIAL'));
        $brands = array_values(array_filter($data['brands'], fn ($b) => in_array('/brands/'.$b['slug'], $paths, true) && collect($products)->contains(fn ($p) => $p['brandId'] === $b['id'])));

        return ['controls' => $controls, 'rows' => $rows, 'data' => ['pages' => $pages, 'products' => $products, 'brands' => $brands, 'media' => $data['media']], 'paths' => $paths];
    }

    public function approvedRoute(string $path): ?array
    {
        if (! $this->policy->entryAt($path)) {
            return null;
        }
        $runtime = $this->load();
        $binding = $this->policy->resolveReleaseRoute($path, $runtime['rows']);
        $row = $binding ? collect($runtime['rows'])->first(fn ($r) => $r['entry']['path'] === $binding['entry']['path']) : null;

        return ($row['state']['released'] ?? false) && $runtime['data'] ? [...$runtime, 'entry' => $row['entry'], 'row' => $row] : null;
    }

    public function publicRouteMetadata(string $path, bool $query = false): ?array
    {
        $route = $this->approvedRoute($path);
        if (! $route) {
            return null;
        }
        $content = collect($route['data']['pages'])->firstWhere('id', $route['entry']['id']);

        return $this->metadata->releaseMetadata($route['entry'], ['origin' => $route['controls']['origin'], 'index' => $route['row']['state']['index'], 'query' => $query, 'author' => data_get($content, 'author.name'), 'publishedAt' => $content['publishedAt'] ?? null, 'updatedAt' => $content['updatedAt'] ?? null]);
    }

    public function releaseSearch(string $query): array
    {
        return $this->policy->searchRegistry($this->load()['rows'], $query);
    }
}
