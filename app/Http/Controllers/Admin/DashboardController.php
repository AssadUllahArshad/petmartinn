<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Affiliate\ClickAnalytics;
use App\Http\Controllers\Controller;
use App\Models\AffiliateClick;
use App\Models\Content;
use App\Models\Product;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;

class DashboardController extends Controller
{
    public function __invoke(ClickAnalytics $analytics): View
    {
        Gate::authorize('editor');
        $stats = ['Real Products' => Product::where('isDemo', false)->where('source', '<>', 'AMAZON_MOCK')->count(), 'Published articles' => Content::where('status', 'PUBLISHED')->where('type', '<>', 'PAGE')->count(), 'Reviews' => Content::where('type', 'REVIEW')->count(), 'Comparisons' => Content::where('type', 'COMPARISON')->count(), 'Affiliate clicks' => AffiliateClick::count()];

        return view('admin.dashboard', ['stats' => $stats, 'recent' => Content::orderByDesc('updatedAt')->limit(8)->get(), 'reviewQueue' => Content::where('status', 'NEEDS_REVIEW')->orderBy('updatedAt')->limit(8)->get(), 'topProducts' => $analytics->products(take: 5), 'topArticles' => $analytics->articles(take: 5)]);
    }
}
