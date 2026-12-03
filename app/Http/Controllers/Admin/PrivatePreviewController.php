<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Editorial\PrivatePreviewService;
use App\Domain\Frontend\Presentation;
use App\Domain\Frontend\PublishedCatalog;
use App\Domain\Release\ReleasePolicy;
use App\Http\Controllers\Controller;
use App\Models\EditorialRecord;
use App\Models\Media;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PrivatePreviewController extends Controller
{
    public function article(string $id, PrivatePreviewService $service, PublishedCatalog $catalog, Presentation $present): Response
    {
        $content = $service->find($id);
        abort_unless($content, 404);
        $data = $service->viewData($content);
        $frame = $catalog->load();
        $urls = array_values(array_filter([$content['image'], ...array_map(fn ($b) => data_get($b, 'type') === 'image' ? data_get($b, 'url') : null, is_array($content['blocks']) ? $content['blocks'] : [])]));
        $evidence = EditorialRecord::where('kind', 'article-image-evidence')->get()->keyBy(fn ($e) => data_get($e->data, 'mediaId'));
        $frame['media'] = $frame['media']->concat(Media::whereIn('url', $urls)->get()->each(fn ($m) => $m->setAttribute('provenance', $evidence->get($m->id)?->data)))->unique('id')->values();

        return response()->view('admin.private-article', [...$data, 'frame' => $frame, 'present' => $present, 'title' => 'Private review: '.$content['title'], 'canonical' => 'https://petsmartinn.com'.$data['path']], 200, ['X-Robots-Tag' => 'noindex, nofollow', 'Cache-Control' => 'private, no-store']);
    }

    public function site(Request $request, ReleasePolicy $policy, ?string $segments = null): Response
    {
        $query = [];
        foreach ($request->query() as $key => $value) {
            $query[$key] = is_array($value) ? implode(',', $value) : $value;
        }
        $encoded = str_replace('~', '%7E', str_replace('%2A', '*', http_build_query($query, '', '&', PHP_QUERY_RFC1738)));

        return redirect($policy->releaseHref('/'.trim($segments ?? '', '/')).($encoded !== '' ? '?'.$encoded : ''), 307);
    }
}
