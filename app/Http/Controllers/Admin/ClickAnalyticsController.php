<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Affiliate\AlternativeService;
use App\Domain\Affiliate\ClickAnalytics;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ClickAnalyticsController extends Controller
{
    public function __invoke(Request $request, ClickAnalytics $analytics): View
    {
        Gate::authorize('editor');

        return view('admin.click-analytics', [...$analytics->report($request->only(['from', 'to', 'contentType'])), 'alternativeClicks' => app(AlternativeService::class)->recentClicks()]);
    }
}
