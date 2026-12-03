<?php

use App\Http\Controllers\Admin\AffiliateController;
use App\Http\Controllers\Admin\AmazonController;
use App\Http\Controllers\Admin\ClickAnalyticsController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\EvidenceIntakeController;
use App\Http\Controllers\Admin\MediaController;
use App\Http\Controllers\Admin\MutationController;
use App\Http\Controllers\Admin\PrivatePreviewController;
use App\Http\Controllers\Admin\ResourceController;
use App\Http\Controllers\Admin\SessionController;
use App\Http\Controllers\Admin\SuitabilityController;
use App\Http\Controllers\AffiliateRedirectController;
use App\Http\Controllers\AlternativeRedirectController;
use App\Http\Controllers\EditorialImageController;
use App\Http\Controllers\PublicController;
use App\Http\Controllers\SearchSuggestionsController;
use App\Http\Controllers\SeoController;
use App\Http\Controllers\SiteIconController;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

Route::get('/site-icon/{file}', SiteIconController::class)->where('file', '[a-z0-9.-]+')->name('site-icon');

Route::get('/admin/login', [SessionController::class, 'create'])->name('admin.login');
Route::post('/admin/login', [SessionController::class, 'store'])->name('admin.login.store');
Route::post('/admin/logout', [SessionController::class, 'destroy'])->middleware('active.admin')->name('admin.logout');
Route::get('/go/alternative/{alternativeId}/{articleId}', AlternativeRedirectController::class)->name('affiliate.alternative.redirect');
Route::get('/go/{productId}', AffiliateRedirectController::class)->name('affiliate.redirect');
Route::get('/api/search/suggestions', SearchSuggestionsController::class);
Route::middleware('active.admin')->group(function (): void {
    Route::get('/admin/referral-preview/{id}', [PrivatePreviewController::class, 'article'])->name('admin.referral-preview');
    Route::get('/admin/site-preview/{segments?}', [PrivatePreviewController::class, 'site'])->where('segments', '.*');
    Route::view('/admin/advanced', 'admin.advanced')->name('admin.advanced');
    Route::get('/release-preview/{segments?}', fn () => redirect()->route('admin.advanced', [], 307))->where('segments', '.*');
    Route::get('/admin/suitability', [SuitabilityController::class, 'index'])->name('admin.suitability');
    Route::post('/admin/suitability', [SuitabilityController::class, 'store'])->name('admin.suitability.store');
    Route::get('/admin/suitability/replay/{id}', [SuitabilityController::class, 'replay'])->name('admin.suitability.replay');
    Route::post('/api/admin/evidence-intake/{id}/review', [EvidenceIntakeController::class, 'review']);
    Route::post('/api/admin/suitability', [SuitabilityController::class, 'store']);
    Route::post('/api/admin/amazon/{action}', AmazonController::class);
    Route::get('/api/admin/affiliate-links', [AffiliateController::class, 'index']);
    Route::post('/api/admin/affiliate-links/bulk', [AffiliateController::class, 'bulk']);
    Route::post('/api/admin/affiliate-links/{productId}/verify', [AffiliateController::class, 'verify']);
    Route::post('/api/admin/affiliate-links/{productId}', [AffiliateController::class, 'save']);
    Route::post('/api/media', [MediaController::class, 'store']);
    Route::patch('/api/media', [MediaController::class, 'update']);
    Route::delete('/api/media', [MediaController::class, 'destroy']);
    Route::get('/admin/amazon/{section}', function (string $section) {
        Gate::authorize(in_array($section, ['import-rules'], true) ? 'owner' : 'editor');
        abort_unless(in_array($section, ['product-finder', 'imported', 'import-rules', 'logs'], true), 404);

        return view('admin.amazon', ['tab' => $section]);
    });
    Route::get('/admin/settings/amazon', function () {
        Gate::authorize('owner');

        return view('admin.amazon', ['tab' => 'settings']);
    });
    Route::get('/admin/affiliate-clicks', ClickAnalyticsController::class)->name('admin.affiliate-clicks');
    Route::get('/admin', DashboardController::class)->name('admin.dashboard');
    Route::get('/admin/{resource}', [ResourceController::class, 'index'])->name('admin.resource');
    Route::get('/admin/{resource}/{id}', [ResourceController::class, 'edit'])->name('admin.record');
    Route::post('/api/admin/{resource}/{id?}', [MutationController::class, 'store'])->name('admin.mutate');
    Route::delete('/api/admin/{resource}/{id}', [MutationController::class, 'destroy'])->name('admin.delete');
});

Route::get('/media/image', EditorialImageController::class);
Route::get('/robots.txt', [SeoController::class, 'robots']);
Route::get('/sitemap.xml', [SeoController::class, 'sitemap']);
Route::get('/product/{slug}', [PublicController::class, 'reference']);
Route::get('/authors/{slug}', [PublicController::class, 'author']);
Route::get('/', PublicController::class);
Route::get('/{segments}', PublicController::class)->where('segments', '(?!admin(?:/|$)|api(?:/|$)|go(?:/|$)|release-preview(?:/|$)).*');
