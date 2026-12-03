<?php

namespace App\Domain\Admin;

use App\Domain\Evidence\ManifestPolicy;
use App\Models\Category;
use App\Models\Content;
use App\Models\EditorialRecord;

class EditorialWorkspace
{
    public const READ_ONLY = ['articles', 'dogs', 'cats', 'schema', 'sitemap', 'indexing-controls', 'medical-reviews', 'source-verification'];

    public function data(string $resource, string $search): array
    {
        $editable = in_array($resource, ResourceRegistry::WORKSPACES, true);
        $withResearch = in_array($resource, ['research-queue', 'keyword-research', 'competitors', 'sources', 'editorial-workflow', 'internal-links', 'source-verification'], true);
        $first = $withResearch ? $this->research('research-data.json') : [];
        $expansion = $withResearch ? $this->research('expansion-data.json') : [];
        $roadmap = $withResearch ? $this->research('phase-1-roadmap.json') : [];
        $articles = Content::with(['author', 'reviewer', 'sources'])->when($search !== '', fn ($q) => $q->where('title', 'ilike', '%'.$search.'%'))->when($resource === 'medical-reviews', fn ($q) => $q->where('type', 'HEALTH'))->orderByDesc('updatedAt')->limit(500)->get();
        $readiness = [];
        foreach ($articles as $article) {
            $readiness[$article->id] = $article->status !== 'PUBLISHED' ? 'Private draft' : (data_get($article->seo, 'noindex') || ! app(ManifestPolicy::class)->meaningful($article) ? 'Noindex / incomplete' : 'Eligible when site is live');
        }

        return ['registry' => app(ResourceRegistry::class), 'resource' => $resource, 'title' => app(ResourceRegistry::class)->label($resource), 'search' => $search, 'editable' => $editable, 'records' => $editable ? EditorialRecord::where('kind', $resource)->when($search !== '', fn ($q) => $q->where('title', 'ilike', '%'.$search.'%'))->orderByDesc('updatedAt')->limit(100)->get() : collect(), 'articles' => $articles, 'readiness' => $readiness, 'categories' => in_array($resource, ['dogs', 'cats'], true) ? Category::where('path', 'like', '/'.$resource.'%')->orderBy('order')->get() : collect(), 'candidates' => [...($first['candidates'] ?? []), ...($expansion['productCandidates'] ?? [])], 'competitors' => [...($first['sources'] ?? []), ...($expansion['competitorEvidence'] ?? [])], 'links' => [...($first['proposedLinks'] ?? []), ...($expansion['proposedLinks'] ?? [])], 'roadmap' => $roadmap['articles'] ?? []];
    }

    private function research(string $name): array
    {
        return json_decode(file_get_contents(database_path('schema/research/'.$name)), true, 512, JSON_THROW_ON_ERROR);
    }
}
