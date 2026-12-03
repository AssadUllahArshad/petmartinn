<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Admin\EditorialWorkspace;
use App\Domain\Admin\ResourceRegistry;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Content;
use App\Models\EditorialRecord;
use App\Models\Product;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ResourceController extends Controller
{
    public function index(Request $request, string $resource, ResourceRegistry $registry): View
    {
        Gate::authorize('editor');
        if ($resource === 'affiliate-links') {
            return view('admin.affiliate');
        }
        if ($resource === 'media') {
            return view('admin.media');
        }
        if ($resource === 'audit-log') {
            return view('admin.list', ['resource' => $resource, 'title' => 'Audit history', 'rows' => AuditLog::with('admin')->orderByDesc('createdAt')->paginate(100), 'editable' => false]);
        }
        if ($resource === 'article-revisions') {
            return view('admin.list', ['resource' => $resource, 'title' => 'Article revisions', 'rows' => EditorialRecord::where('kind', 'article-revisions')->orderByDesc('updatedAt')->paginate(20), 'editable' => false]);
        }
        if (in_array($resource, [...EditorialWorkspace::READ_ONLY, ...ResourceRegistry::WORKSPACES], true)) {
            if (in_array($resource, ResourceRegistry::WORKSPACES, true)) {
                $registry->authorize($resource);
            }
            $search = is_string($request->query('q')) ? mb_substr($request->query('q'), 0, 200) : '';

            return view('admin.editorial-workspace', app(EditorialWorkspace::class)->data($resource, $search));
        }
        if ($resource === 'seo') {
            return view('admin.seo', ['content' => Content::orderByDesc('updatedAt')->paginate(50), 'products' => Product::orderByDesc('updatedAt')->limit(200)->get()]);
        }
        $registry->authorize($resource);
        if (in_array($resource, ['settings', 'homepage'], true)) {
            return view('admin.editor', compact('resource'));
        }
        $query = $registry->query($resource);
        $model = $registry->model($resource);
        if (isset(ResourceRegistry::EVIDENCE[$resource])) {
            $field = match ($resource) {
                'page-manifest' => 'title', 'product-truth' => 'title', 'product-specs' => 'specKey','use-cases' => 'name','evidence-sources' => 'title',default => 'id'
            };
        } else {
            $field = in_array($resource, ['categories', 'brands', 'authors', 'users', 'clusters'], true) ? 'name' : ($resource === 'navigation' ? 'label' : 'title');
        }
        if ($request->filled('q')) {
            $text = '%'.mb_substr($request->string('q'), 0, 200).'%';
            if ($resource === 'products') {
                $query->where(fn ($q) => $q->where('title', 'ilike', $text)->orWhere('slug', 'ilike', $text)->orWhereHas('brand', fn ($brand) => $brand->where('name', 'ilike', $text)));
            } else {
                $query->where($field, 'ilike', $text);
            }
        }
        if ($request->filled('status') && in_array($request->input('status'), ['DRAFT', 'NEEDS_REVIEW', 'REVIEWED', 'PUBLISHED'], true) && ! in_array($resource, [...ResourceRegistry::WORKSPACES, 'users', 'authors', 'navigation'], true)) {
            $query->where('status', $request->input('status'));
        }
        $order = $request->input('sort') === 'title' || ! $model->getUpdatedAtColumn() ? $field : 'updatedAt';
        if ($resource === 'content-audits') {
            $order = 'reviewedAt';
        }
        $rows = $query->orderBy($order, in_array($order, ['updatedAt', 'reviewedAt'], true) ? 'desc' : 'asc')->paginate(20)->withQueryString();

        return view(isset(ResourceRegistry::EVIDENCE[$resource]) ? 'admin.evidence-list' : 'admin.list', ['resource' => $resource, 'title' => $registry->label($resource), 'rows' => $rows, 'editable' => true]);
    }

    public function edit(string $resource, string $id, ResourceRegistry $registry): View
    {
        $registry->authorize($resource);
        if ($id !== 'new') {
            $registry->query($resource)->findOrFail($id);
        }

        return view('admin.editor', compact('resource', 'id'));
    }
}
