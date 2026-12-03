<?php

namespace App\Domain\Seo;

use App\Domain\Frontend\PublishedCatalog;
use App\Models\EditorialRecord;
use App\Models\PageManifest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RedirectPolicy
{
    public const ALIASES = ['/shop' => '/best', '/shop-all' => '/best', '/products' => '/best', '/catalog' => '/best', '/dog-harnesses' => '/dogs/harnesses', '/dog-leashes' => '/dogs/leashes', '/dog-collars' => '/dogs/collars', '/dog-beds' => '/dogs/beds', '/dogs/travel' => '/dogs/car-safety', '/cats/travel' => '/cats/travel-safety'];

    public function safe(string $path): bool
    {
        return (bool) preg_match('~^/(?!/)[a-zA-Z0-9/_-]*$~D', $path) && ! preg_match('~^/(admin|api|go|release-preview|internal|debug|recovery)(/|$)~i', $path);
    }

    public function validate(array $data, ?string $id): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['laravel.redirect-governance']);
        $from = $data['from'] ?? '';
        $to = $data['to'] ?? '';
        if (! $this->safe($from) || ! $this->safe($to)) {
            $this->fail('Use internal paths outside protected application routes.');
        }
        $rows = EditorialRecord::where('kind', 'redirects')->when($id, fn ($q) => $q->where('id', '<>', $id))->where('data->status', 'ACTIVE')->get();
        $edges = $rows->map(fn ($r) => ['from' => data_get($r->data, 'from'), 'to' => data_get($r->data, 'to')])->all();
        if (($data['status'] ?? '') === 'ACTIVE' && collect($edges)->contains(fn ($e) => $e['from'] === $from)) {
            $this->fail('This source path already has an active redirect.');
        }if (array_key_exists($from, self::ALIASES)) {
            $this->fail('This path already has a built-in retirement redirect.');
        }
        foreach (PageManifest::whereHas('content', fn ($q) => $q->where('status', 'PUBLISHED'))->with('content')->get() as $manifest) {
            $c = $manifest->content;
            $legacy = app(ContentPath::class)->path((object) ['type' => $c->type, 'slug' => $c->slug, 'species' => $c->species]);
            if ($legacy !== $manifest->slug) {
                $edges[] = ['from' => $legacy, 'to' => $manifest->slug];
            }
        }
        foreach (self::ALIASES as $source => $target) {
            $edges[] = ['from' => $source, 'to' => $target];
        }$seen = [$from => true];
        $next = $to;
        while ($next) {
            if (isset($seen[$next])) {
                $this->fail('Redirect loop detected.');
            }$seen[$next] = true;
            $edge = collect($edges)->firstWhere('from', $next);
            $next = $edge['to'] ?? null;
        }
        if (($data['status'] ?? '') === 'ACTIVE' && ! in_array($to, app(PublishedCatalog::class)->load()['paths'], true)) {
            $this->fail('Replacement must be an existing public page or editorial hub.');
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['data' => $message]);
    }
}
