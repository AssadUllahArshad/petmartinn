<?php

namespace App\Http\Controllers;

use App\Domain\Affiliate\AlternativeService;
use App\Domain\Frontend\PublishedCatalog;
use App\Models\EditorialRecord;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AlternativeRedirectController extends Controller
{
    public function __invoke(Request $request, string $alternativeId, string $articleId, AlternativeService $service, PublishedCatalog $catalog): Response
    {
        $article = $catalog->load()['pages']->firstWhere('id', $articleId);
        $alternative = $service->forReview($article)->firstWhere('id', $alternativeId);
        abort_unless($alternative, 404);
        $click = new EditorialRecord;
        $click->forceFill(['kind' => AlternativeService::CLICK_KIND, 'title' => 'Alternative outbound click', 'data' => (object) [
            'alternativeId' => $alternative->id, 'alternativeName' => data_get($alternative->data, 'name'), 'reviewedProductId' => data_get($alternative->data, 'productId'), 'articleId' => $articleId, 'articleTitle' => $article->title,
            'destination' => data_get($alternative->data, 'affiliateUrl'), 'ctaText' => 'Check Alternative on Amazon', 'clickedAt' => now()->utc()->toIso8601String(),
        ]])->save();

        return response('', 302, ['Location' => data_get($alternative->data, 'affiliateUrl'), 'Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer']);
    }
}
