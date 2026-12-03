<?php

namespace App\Domain\InternalLinks;

use App\Domain\Editorial\SourceContract;

class LinkPolicy
{
    public function reference(): array
    {
        static $ref;

        return $ref ??= json_decode(file_get_contents(database_path('schema/internal-links-reference.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function validate(string $kind, array $value): void
    {
        app(SourceContract::class)->parse(json_decode(json_encode($value, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR), $this->reference()['schemas'][$kind]);
    }

    public function publicLinkEligible(array $source, array $target, array $activation): bool
    {
        return $source['status'] === 'PUBLIC_LIVE' && $target['status'] === 'PUBLIC_LIVE' && ! $source['blocked'] && ! $target['blocked'] && ! $source['is_demo'] && ! $target['is_demo'] && collect($activation)->every(fn ($v) => (bool) $v) && $source['public_page'] && $target['public_page'] && $source['http_status'] === 200 && $source['redirect_to'] === null && $target['http_status'] === 200 && $target['redirect_to'] === null && $target['path'] !== null && preg_match('~^/(?!/)~', $target['path']) && ! str_contains($target['path'], '?') && ! preg_match('~^/(admin|api|go)(/|$)~', $target['path']);
    }

    public function renderPublicLink(array $edge, array $source, array $target, array $activation): ?array
    {
        if ($edge['render_state'] !== 'PUBLIC_RENDERABLE' || ! $edge['PUBLIC_LINK_ELIGIBLE'] || ! $this->publicLinkEligible($source, $target, $activation)) {
            return null;
        }

        return ['href' => $target['path'], 'anchor' => $edge['suggested_anchor'], 'rel' => null];
    }

    public function validateEdges(array $nodes, array $edges): array
    {
        $ids = array_column($nodes, 'page_id');
        if (count(array_unique($ids)) !== count($nodes)) {
            throw new \InvalidArgumentException('Duplicate graph owner');
        }
        foreach ($nodes as $node) {
            $this->validate('node', $node);
        }
        $seen = [];
        foreach ($edges as $edge) {
            $this->validate('edge', $edge);
            if (! in_array($edge['from_page_id'], $ids, true) || ! in_array($edge['to_page_id'], $ids, true) || $edge['from_page_id'] === $edge['to_page_id']) {
                throw new \InvalidArgumentException('Missing/self graph target');
            }
            $key = $edge['from_page_id'].'|'.$edge['to_page_id'];
            if (isset($seen[$key])) {
                throw new \InvalidArgumentException('Duplicate destination edge on one page');
            }
            $seen[$key] = true;
            $target = collect($nodes)->firstWhere('page_id', $edge['to_page_id']);
            if ($target['is_demo'] && $edge['PUBLIC_LINK_ELIGIBLE']) {
                throw new \InvalidArgumentException('Demo leakage');
            }
            if ($edge['render_state'] === 'PUBLIC_RENDERABLE' && ! $edge['PUBLIC_LINK_ELIGIBLE']) {
                throw new \InvalidArgumentException('Unapproved activation');
            }
        }

        return ['nodes' => count($nodes), 'edges' => count($edges)];
    }

    public function resolvePreferredTarget(array $target, array $nodes): ?array
    {
        if ($target['status'] !== 'RETIRED' && $target['redirect_to'] === null) {
            return $target;
        }
        if (! $target['redirect_to'] || ! preg_match('~^/(?!/)~', $target['redirect_to']) || str_contains($target['redirect_to'], '?')) {
            return null;
        }

        return collect($nodes)->first(fn ($n) => $n['path'] === $target['redirect_to'] && $n['status'] === 'PUBLIC_LIVE' && $n['public_page'] && ! $n['blocked'] && ! $n['is_demo'] && $n['http_status'] === 200 && $n['redirect_to'] === null);
    }
}
