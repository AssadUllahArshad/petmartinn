<?php

namespace App\Domain\Release;

use App\Domain\IntentValidation\OverlapPolicy;

class ReleasePolicy
{
    public function reference(): array
    {
        static $ref;

        return $ref ??= json_decode(file_get_contents(database_path('schema/release-reference.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function releasePath(string $path): string
    {
        return ['/compare' => '/comparisons', '/journal' => '/blog', '/how-we-choose' => '/how-we-choose-products'][$path] ?? $path;
    }

    public function releaseHref(string $path): string
    {
        $path = $this->releasePath($path);

        return '/release-preview'.($path === '/' ? '' : $path);
    }

    public function previewLink(bool|string $preview, string $path): string
    {
        return $preview === true ? $this->releaseHref($path) : $this->releasePath($path);
    }

    public function previewRole(string $role, bool $active): bool
    {
        return $active && in_array($role, ['OWNER', 'EDITOR'], true);
    }

    public function fictionalBrand(string $name): bool
    {
        return preg_match('/^(softpaw studio|trail\s*&\s*tail|whisker\s*&\s*co\.?)$/iD', trim($name)) === 1;
    }

    private function loopback(?string $url): bool
    {
        $normalized = $url ? app(OverlapPolicy::class)->comparableUrl($url) : null;
        $host = $normalized ? parse_url($normalized, PHP_URL_HOST) : null;

        return in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true);
    }

    public function localPreviewEnvironment(array $input): bool
    {
        return $this->loopback($input['requestUrl']) && $this->loopback($input['authUrl'] ?? null) && $input['demoMode'] === true;
    }

    public function localPreviewAllowed(array $input): bool
    {
        return $this->localPreviewEnvironment($input) && $this->previewRole($input['role'] ?? '', ($input['active'] ?? null) === true);
    }

    public function publicOrigin(?string $value): ?string
    {
        $raw = $value ? parse_url(trim($value)) : false;
        if ($raw === false || strtolower($raw['scheme'] ?? '') !== 'https' || ! empty($raw['user']) || ! empty($raw['pass']) || ! empty($raw['query']) || ! empty($raw['fragment'])) {
            return null;
        }
        $normalized = app(OverlapPolicy::class)->comparableUrl($value);
        $url = $normalized ? parse_url($normalized) : false;
        if (! $url || ($url['path'] ?? '/') !== '/' || preg_match('/^(localhost|127\.|0\.|\[?::1\]?)/i', $url['host']) || ! str_contains($url['host'], '.')) {
            return null;
        }

        return 'https://'.$url['host'].(isset($url['port']) && $url['port'] !== 443 ? ':'.$url['port'] : '');
    }

    public function releaseControls(array $env, bool $demoMode): array
    {
        $origin = $this->publicOrigin($env['SITE_URL'] ?? null);
        $enabled = ($env['PUBLIC_RELEASE_ENABLED'] ?? null) === 'true' && ! $demoMode && $origin !== null;

        return ['enabled' => $enabled, 'indexing' => $enabled && ($env['PUBLIC_INDEX_ENABLED'] ?? null) === 'true', 'sitemap' => $enabled && ($env['PUBLIC_SITEMAP_ENABLED'] ?? null) === 'true', 'origin' => $origin];
    }

    public function entryAt(string $path): ?array
    {
        return collect($this->reference()['entries'])->firstWhere('path', $path);
    }

    public function localEntryAt(string $path): ?array
    {
        return $this->entryAt($path) ?? collect($this->reference()['localExpansionEntries'])->firstWhere('path', $path);
    }

    public function eligibility(array $entry, array $controls, ?array $approval = null): array
    {
        $held = str_starts_with($entry['release_status'], 'HOLD');
        $registered = collect($this->reference()['entries'])->contains(fn ($p) => $p['id'] === $entry['id'] && $p['path'] === $entry['path'] && $p['type'] === $entry['type']) && ! $this->fictionalBrand($entry['title']);
        $released = $registered && $controls['enabled'] && ($approval['editor'] ?? false) && $approval['owner'] && $approval['hashMatches'] && $approval['responsible'] && (! $held || $approval['holdCleared']) && ! $approval['redirect'];
        $index = $released && ($approval['public200'] ?? false) && $controls['indexing'] && $entry['index_intent'] === 'INDEX_AFTER_APPROVAL';

        return ['released' => $released, 'index' => $index, 'sitemap' => $index && $controls['sitemap'], 'search' => $released && ! in_array($entry['type'], ['SEARCH', 'HEALTH_SCOPE_HUB'], true) && ! preg_match('/NOINDEX_TRUST_OR_METHOD/', $entry['index_intent']), 'held' => $held && ! ($approval['holdCleared'] ?? false)];
    }

    public function approvalEvidence(array $entry, string $hash, array $records, array $audits, array $admins, bool $available, bool $responsible, bool $redirect): array
    {
        $matches = array_values(array_filter(array_map(fn ($r) => data_get($r, 'data'), $records), fn ($d) => (is_array($d) || is_object($d)) && data_get($d, 'path') === $entry['path']));
        $record = count($matches) === 1 ? $matches[0] : null;
        $proof = fn ($action, $roles) => is_string(data_get($record, $action)) && collect($audits)->contains(fn ($a) => $a['id'] === data_get($record, $action) && $a['entityId'] === $entry['id'] && $a['action'] === $action && $a['detail'] === $hash && collect($admins)->contains(fn ($u) => $u['id'] === $a['adminId'] && in_array($u['role'], $roles, true)));
        $owner = $proof('OWNER_APPROVED', ['OWNER']);

        return ['editor' => $proof('EDITOR_APPROVED', ['OWNER', 'EDITOR']), 'owner' => $owner, 'hashMatches' => data_get($record, 'version') === 1 && data_get($record, 'status') === 'RELEASE_APPROVED' && data_get($record, 'fingerprint') === $hash && $available, 'responsible' => $responsible || $entry['type'] === 'PAGE' && $owner, 'holdCleared' => data_get($record, 'holdCleared') === true, 'public200' => $proof('QA_HTTP_200', ['OWNER', 'EDITOR']), 'redirect' => $redirect];
    }

    public function selectSitemap(array $rows, array $controls): array
    {
        if (! $controls['origin'] || ! $controls['enabled'] || ! $controls['indexing'] || ! $controls['sitemap']) {
            return [];
        }
        $counts = array_count_values(array_map(fn ($r) => $r['entry']['path'], $rows));

        return array_map(fn ($r) => ['url' => $controls['origin'].$r['entry']['path']], array_values(array_filter($rows, fn ($r) => $r['state']['sitemap'] && $counts[$r['entry']['path']] === 1)));
    }

    public function searchRegistry(array $rows, string $query): array
    {
        $q = mb_strtolower(mb_substr(trim($query), 0, 200));
        if ($q === '') {
            return [];
        }

        return array_map(fn ($r) => ['title' => $r['entry']['title'], 'href' => $r['entry']['path'], 'type' => $r['entry']['type']], array_values(array_filter($rows, fn ($r) => $r['state']['search'] && ! $this->fictionalBrand($r['entry']['title']) && str_contains(mb_strtolower($r['entry']['title'].' '.$r['entry']['meta_description'].' '.($r['text'] ?? '')), $q))));
    }

    public function allowedReleaseLink(string $href, array $paths): bool
    {
        if (! str_starts_with($href, '/')) {
            return preg_match('/^(https?:|mailto:|tel:|#)/', $href) === 1;
        }

        return ! str_starts_with($href, '//') && in_array(preg_split('/[?#]/', $href)[0], $paths, true);
    }

    public function routeTemplate(array $entry): string
    {
        return $entry['type'] !== 'PAGE' ? $entry['type'] : (in_array($entry['path'], ['/dogs', '/cats'], true) ? 'SPECIES_HUB' : (preg_match('~^/(dogs|cats)/[^/]+$~D', $entry['path']) ? 'CATEGORY' : (str_starts_with($entry['path'], '/how-we-choose/') ? 'METHODOLOGY' : 'TRUST_PAGE')));
    }

    public function resolveReleaseRoute(string $path, array $rows): ?array
    {
        $matches = array_values(array_filter($rows, fn ($r) => $r['entry']['path'] === $path && $r['state']['released']));
        if (count($matches) !== 1) {
            return null;
        }
        $entry = $matches[0]['entry'];

        return ['entry' => $entry, 'contentId' => str_starts_with($entry['id'], 'surface:') ? null : $entry['id'], 'template' => $this->routeTemplate($entry)];
    }
}
