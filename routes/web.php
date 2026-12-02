<?php

use App\Http\Middleware\EnsureTeamMembership;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

$publicSite = \App\Http\Controllers\PublicSiteController::class;
foreach (['roadmap', 'how-it-works', 'security', 'compare', 'data-sources'] as $page) {
    Route::get('/'.$page, [$publicSite, 'page'])->defaults('page', $page)->name('marketing.'.$page);
    Route::get('/'.$page.'.md', [$publicSite, 'markdown'])->defaults('page', $page)->name('marketing.markdown.'.$page);
}
Route::get('/index.md', [$publicSite, 'markdown'])->defaults('page', 'home')->name('marketing.markdown.home');
Route::get('/compare/{competitor}.md', [$publicSite, 'comparisonMarkdown'])
    ->whereIn('competitor', array_keys(config('comparisons')))->name('marketing.markdown.comparison');
Route::get('/compare/{competitor}', [$publicSite, 'comparison'])
    ->whereIn('competitor', array_keys(config('comparisons')))->name('marketing.comparison');
Route::get('/sitemap.xml', [$publicSite, 'sitemap'])->name('marketing.sitemap');
Route::get('/llms.txt', [$publicSite, 'llms'])->name('marketing.llms');
Route::get('/llms-full.txt', [$publicSite, 'llmsFull'])->name('marketing.llms-full');

Route::prefix('{current_team}')
    ->middleware(['auth', 'verified', \App\Http\Middleware\EnsureOwnerMfa::class, EnsureTeamMembership::class])
    ->group(function () {
        Route::get('dashboard', \App\Http\Controllers\DashboardController::class)->name('dashboard');
        $findings=\App\Http\Controllers\FindingController::class;
        Route::get('findings',[$findings,'index'])->name('findings.index');
        Route::post('findings/bulk-acknowledge',[$findings,'bulk'])->name('findings.bulk');
        Route::get('findings/{findingId}',[$findings,'show'])->whereNumber('findingId')->name('findings.show');
        Route::patch('findings/{findingId}',[$findings,'update'])->whereNumber('findingId')->name('findings.update');
        Route::get('audit-log',\App\Http\Controllers\AuditLogController::class)->name('audit.index');
        $alerts = \App\Http\Controllers\AlertSettingsController::class;
        Route::get('settings/alerts',[$alerts,'index'])->name('alerts.index');
        Route::post('settings/alerts/channels',[$alerts,'store'])->name('alerts.store');
        Route::patch('settings/alerts/channels/{channelId}',[$alerts,'update'])->whereNumber('channelId')->name('alerts.update');
        Route::delete('settings/alerts/channels/{channelId}',[$alerts,'destroy'])->whereNumber('channelId')->name('alerts.destroy');
        Route::post('settings/alerts/channels/{channelId}/test',[$alerts,'test'])->whereNumber('channelId')->middleware('throttle:6,1')->name('alerts.test');
        Route::put('settings/alerts/rules',[$alerts,'rules'])->name('alerts.rules');
        $github = \App\Http\Controllers\GitHub\ConnectionController::class;
        Route::get('github', [$github,'index'])->name('github.index');
        Route::post('github/connect', [$github,'start'])->name('github.start')->middleware('throttle:10,1');
        Route::post('github/import', [$github,'import'])->name('github.import')->middleware('throttle:20,1');
        Route::delete('github/{connectionId}', [$github,'disconnect'])->whereNumber('connectionId')->name('github.disconnect');
        $dependabot=\App\Http\Controllers\GitHub\DependabotController::class;
        Route::get('assets/{assetId}/dependabot',[$dependabot,'show'])->whereNumber('assetId')->name('dependabot.show');
        Route::post('assets/{assetId}/dependabot',[$dependabot,'update'])->whereNumber('assetId')->middleware('throttle:6,1')->name('dependabot.update');
        $controller = \App\Http\Controllers\Inventory\AssetController::class;
        Route::get('assets', [$controller, 'index'])->name('assets.index');
        Route::post('assets', [$controller, 'store'])->name('assets.store');
        Route::post('assets/import', [$controller, 'import'])->name('assets.import')->middleware('throttle:20,1');
        Route::get('assets/{assetId}', [$controller, 'show'])->whereNumber('assetId')->name('assets.show');
        Route::delete('assets/{assetId}', [$controller, 'destroy'])->whereNumber('assetId')->name('assets.destroy');
        Route::post('assets/{assetId}/scan', [$controller, 'scan'])->whereNumber('assetId')->name('assets.scan')->middleware('throttle:20,1');
        Route::post('assets/{assetId}/components', [$controller, 'addComponent'])->whereNumber('assetId')->name('components.store');
        Route::patch('assets/{assetId}/components/{componentId}', [$controller, 'updateComponent'])->whereNumber('assetId')->whereNumber('componentId')->name('components.update');
        Route::delete('assets/{assetId}/components/{componentId}', [$controller, 'removeComponent'])->whereNumber('assetId')->whereNumber('componentId')->name('components.destroy');
    });

Route::middleware(['auth','verified',\App\Http\Middleware\EnsureOwnerMfa::class])->group(function () {
    Route::get('github/callback',[\App\Http\Controllers\GitHub\ConnectionController::class,'callback'])->name('github.callback');
    Route::get('github/setup',[\App\Http\Controllers\GitHub\ConnectionController::class,'setup'])->name('github.setup');
});

require __DIR__.'/settings.php';
