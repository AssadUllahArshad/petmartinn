<?php

namespace App\Domain\Admin;

use App\Models\LegacyModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

class ResourceRegistry
{
    public const CORE = ['products' => 'Product', 'categories' => 'Category', 'brands' => 'Brand', 'authors' => 'Author', 'navigation' => 'NavigationItem', 'users' => 'AdminUser', 'clusters' => 'ContentCluster'];

    public const EVIDENCE = ['page-manifest' => 'PageManifest', 'content-audits' => 'ContentAudit', 'product-truth' => 'Product', 'evidence-sources' => 'EvidenceSource', 'product-specs' => 'ProductSpec', 'use-cases' => 'UseCase', 'use-case-scores' => 'ProductUseCaseScore', 'evidence-relations' => 'ProductEvidenceRelation', 'page-metrics' => 'PageMetric'];

    public const WORKSPACES = ['competitors', 'keyword-research', 'sources', 'research-queue', 'internal-links', 'redirects', 'merchants', 'cta-management', 'editorial-workflow', 'content-updates'];

    public function reference(): array
    {
        static $reference;

        return $reference ??= json_decode(file_get_contents(database_path('schema/cms-reference.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function contentType(string $resource): ?string
    {
        return $this->reference()['contentTypes'][$resource] ?? null;
    }

    public function supported(): array
    {
        return [...array_keys(self::CORE), ...array_keys(self::EVIDENCE), ...array_keys($this->reference()['contentTypes']), ...self::WORKSPACES, 'settings', 'homepage'];
    }

    public function authorize(string $resource): void
    {
        abort_unless(in_array($resource, $this->supported(), true), 404);
        Gate::authorize(in_array($resource, ['users', 'settings', 'homepage', 'redirects'], true) ? 'owner' : 'editor');
    }

    public function model(string $resource): LegacyModel
    {
        $class = 'App\\Models\\'.($this->contentType($resource) ? 'Content' : (self::CORE[$resource] ?? self::EVIDENCE[$resource] ?? (in_array($resource, ['settings', 'homepage'], true) ? 'SiteSetting' : 'EditorialRecord')));

        return new $class;
    }

    public function query(string $resource): Builder
    {
        $query = $this->model($resource)->newQuery();
        if ($type = $this->contentType($resource)) {
            $query->where('type', $type);
        }
        if (in_array($resource, self::WORKSPACES, true)) {
            $query->where('kind', $resource);
        }
        if (in_array($resource, ['settings', 'homepage'], true)) {
            $query->where('key', 'site');
        }

        return $query;
    }

    public function schema(string $resource): array
    {
        if ($this->contentType($resource)) {
            return $this->reference()['schemas']['contentSchema']['properties'];
        }
        $key = ['products' => 'productSchema', 'categories' => 'categorySchema', 'brands' => 'brandSchema', 'authors' => 'authorSchema', 'navigation' => 'navSchema', 'clusters' => 'clusterSchema'][$resource] ?? null;

        return $key ? $this->reference()['schemas'][$key]['properties'] : [];
    }

    public function label(string $resource): string
    {
        foreach ($this->reference()['adminResources'] as [$key, $label]) {
            if ($key === $resource) {
                return $label;
            }
        }

        return str($resource)->headline()->toString();
    }
}
