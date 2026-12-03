<?php

namespace App\Http\Controllers;

use App\Domain\Frontend\PublishedCatalog;
use Illuminate\Http\Response;

class SeoController extends Controller
{
    public function robots(PublicController $public): Response
    {
        $lines = ['User-Agent: *', 'Allow: /', ...array_map(fn ($path) => 'Disallow: '.$path, ['/admin', '/api/', '/go/', '/release-preview', '/admin/site-preview', '/research/', '/debug/', '/internal/', '/recovery/']), '', 'Sitemap: '.$public->origin().'/sitemap.xml', ''];

        return response(implode("\n", $lines), 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    public function sitemap(PublishedCatalog $catalog, PublicController $public): Response
    {
        $frame = $catalog->load();
        $paths = array_filter($frame['paths'], fn ($path) => $catalog->indexable($frame, $path));
        sort($paths);
        $origin = $public->origin();
        $rows = [];
        foreach ($paths as $path) {
            $page = $frame['pages']->first(fn ($c) => $frame['routePaths'][$c->id] === $path);
            $url = $origin.($path === '/' ? '' : $path);
            $rows[] = '<url><loc>'.htmlspecialchars($url, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</loc>'.($page?->updatedAt ? '<lastmod>'.$page->updatedAt->utc()->format('Y-m-d\TH:i:s.v\Z').'</lastmod>' : '').'</url>';
        }

        return response('<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'.implode('', $rows).'</urlset>', 200, ['Content-Type' => 'application/xml; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
}
