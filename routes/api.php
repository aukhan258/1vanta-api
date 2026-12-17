<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\SystemOwner\MasterTemplateController;
use App\Http\Controllers\Api\WebsiteAnalyticsController;
use App\Http\Controllers\Api\WebsiteContentToolsController;
use App\Http\Controllers\Api\WebsiteController;
use App\Http\Controllers\Api\WebsiteDnsController;
use App\Http\Controllers\Api\WebsiteDomainController;
use App\Http\Controllers\Api\WebsiteDomainsController;
use App\Http\Controllers\Api\WebsiteMediaController;
use App\Http\Controllers\Api\WebsitePageController;
use App\Http\Controllers\Api\WebsitePostController;
use App\Http\Controllers\Api\WebsiteSearchConsoleController;
use App\Http\Controllers\Api\WebsiteSeoController;
use App\Http\Controllers\Api\WebsiteTeamMemberController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');
Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');
Route::get('/users', [AuthController::class, 'users'])->middleware('auth:sanctum');
Route::post('/register', [AuthController::class, 'storeUser']);
Route::get('/public-websites', [WebsiteController::class, 'resolve']);
Route::post('/public-websites/blog/{slug}/comments', [WebsitePostController::class, 'storePublicComment'])
    ->middleware('throttle:5,1');
Route::get('/public-websites/sitemap', [WebsiteContentToolsController::class, 'publicSitemap']);
Route::get('/public-websites/llms.txt', [WebsiteContentToolsController::class, 'publicLlmsTxt']);
Route::get('/oauth/google/search-console/callback', [WebsiteSearchConsoleController::class, 'callback']);
Route::get('/websites', [WebsiteController::class, 'index'])->middleware('auth:sanctum');
Route::post('/websites', [WebsiteController::class, 'store'])->middleware('auth:sanctum');

Route::middleware(['auth:sanctum'])->group(function () {
    Route::get('/websites/{website}/posts/comments', [WebsitePostController::class, 'comments']);
    Route::patch('/websites/{website}/posts/comments/{comment}', [WebsitePostController::class, 'moderateComment']);
    Route::delete('/websites/{website}/posts/comments/{comment}', [WebsitePostController::class, 'destroyComment']);
    Route::post('/websites/{website}/posts/generate', [WebsitePostController::class, 'generateDraft'])
        ->middleware('throttle:10,1');
    Route::post('/websites/{website}/posts/generate-excerpt', [WebsitePostController::class, 'generateExcerpt'])
        ->middleware('throttle:20,1');
    Route::post('/websites/{website}/posts/generate-field', [WebsitePostController::class, 'generateSeoField'])
        ->middleware('throttle:20,1');
    Route::get('/websites/{website}/posts', [WebsitePostController::class, 'index']);
    Route::post('/websites/{website}/posts', [WebsitePostController::class, 'store']);
    Route::get('/websites/{website}/posts/{post}/revisions', [WebsitePostController::class, 'revisions']);
    Route::post('/websites/{website}/posts/{post}/revisions/{revision}/restore', [WebsitePostController::class, 'restoreRevision']);
    Route::get('/websites/{website}/posts/{post}', [WebsitePostController::class, 'show']);
    Route::put('/websites/{website}/posts/{post}', [WebsitePostController::class, 'update']);
    Route::delete('/websites/{website}/posts/{post}', [WebsitePostController::class, 'destroy']);
    Route::get('/websites/{website}/search-console', [WebsiteSearchConsoleController::class, 'status']);
    Route::post('/websites/{website}/search-console/connect', [WebsiteSearchConsoleController::class, 'connect']);
    Route::get('/websites/{website}/search-console/sites', [WebsiteSearchConsoleController::class, 'sites']);
    Route::put('/websites/{website}/search-console/site', [WebsiteSearchConsoleController::class, 'selectSite']);
    Route::get('/websites/{website}/search-console/report', [WebsiteSearchConsoleController::class, 'report']);
    Route::get('/websites/{website}/analytics', [WebsiteAnalyticsController::class, 'status']);
    Route::post('/websites/{website}/analytics/connect', [WebsiteAnalyticsController::class, 'connect']);
    Route::get('/websites/{website}/analytics/properties', [WebsiteAnalyticsController::class, 'properties']);
    Route::put('/websites/{website}/analytics/property', [WebsiteAnalyticsController::class, 'selectProperty']);
    Route::get('/websites/{website}/analytics/report', [WebsiteAnalyticsController::class, 'report']);
    Route::get('/websites/{website}/sitemap', [WebsiteContentToolsController::class, 'sitemap']);
    Route::get('/websites/{website}/llms-txt', [WebsiteContentToolsController::class, 'llmsTxt']);
    Route::get('/websites/{website}/dns', [WebsiteDnsController::class, 'index']);
    Route::post('/websites/{website}/dns/records', [WebsiteDnsController::class, 'store']);
    Route::put('/websites/{website}/dns/records/{recordId}', [WebsiteDnsController::class, 'update'])
        ->where('recordId', '[A-Za-z0-9_-]+');
    Route::delete('/websites/{website}/dns/records/{recordId}', [WebsiteDnsController::class, 'destroy'])
        ->where('recordId', '[A-Za-z0-9_-]+');
    Route::get('/websites/{website}/domain', [WebsiteDomainController::class, 'show']);
    Route::post('/websites/{website}/domain/validate', [WebsiteDomainController::class, 'validate']);
    Route::post('/websites/{website}/domain/connect', [WebsiteDomainController::class, 'connect']);
    Route::post('/websites/{website}/domain/verify', [WebsiteDomainController::class, 'verify']);
    Route::get('/websites/{website}/domains', [WebsiteDomainsController::class, 'index']);
    Route::post('/websites/{website}/domains', [WebsiteDomainsController::class, 'store']);
    Route::post('/websites/{website}/domains/{domain}/verify', [WebsiteDomainsController::class, 'verify'])
        ->scopeBindings();
    Route::patch('/websites/{website}/domains/{domain}/primary', [WebsiteDomainsController::class, 'makePrimary'])
        ->scopeBindings();
    Route::delete('/websites/{website}/domains/{domain}', [WebsiteDomainsController::class, 'destroy'])
        ->scopeBindings();
    Route::get('/websites/{website}/creation-status', [WebsiteController::class, 'creationStatus']);
    Route::get('/websites/{website}/design', [WebsiteController::class, 'design']);
    Route::patch('/websites/{website}/design', [WebsiteController::class, 'updateDesign']);
    Route::get('/websites/{website}', [WebsiteController::class, 'show']);
    Route::put('/websites/{website}', [WebsiteController::class, 'update']);
    Route::delete('/websites/{website}', [WebsiteController::class, 'destroy']);
    Route::get('/websites/{website}/media', [WebsiteMediaController::class, 'index']);
    Route::post('/websites/{website}/media', [WebsiteMediaController::class, 'store']);
    Route::patch('/websites/{website}/media/{media}', [WebsiteMediaController::class, 'update']);
    Route::delete('/websites/{website}/media/{media}', [WebsiteMediaController::class, 'destroy']);
    Route::get('/websites/{website}/pages', [WebsitePageController::class, 'index']);
    Route::post('/websites/{website}/pages', [WebsitePageController::class, 'store']);
    Route::put('/websites/{website}/pages/{page}', [WebsitePageController::class, 'update']);
    Route::delete('/websites/{website}/pages/{page}', [WebsitePageController::class, 'destroy']);
    Route::post('/websites/{website}/pages/{page}/seo/report', [WebsiteSeoController::class, 'report'])
        ->scopeBindings();
    Route::post('/websites/{website}/pages/{page}/generate', [WebsiteSeoController::class, 'generate'])
        ->middleware('throttle:10,1')
        ->scopeBindings();
    Route::post('/websites/{website}/pages/{page}/generate-field', [WebsiteSeoController::class, 'generateField'])
        ->middleware('throttle:20,1')
        ->scopeBindings();
});

Route::middleware(['auth:sanctum', 'role:admin,system_owner'])->group(function () {
    Route::get('/websites/{website}/team-members', [WebsiteTeamMemberController::class, 'index']);
    Route::post('/websites/{website}/team-members', [WebsiteTeamMemberController::class, 'store']);
    Route::put('/websites/{website}/team-members/{teamMember}', [WebsiteTeamMemberController::class, 'update']);
    Route::delete('/websites/{website}/team-members/{teamMember}', [WebsiteTeamMemberController::class, 'destroy']);
});

Route::middleware(['auth:sanctum', 'role:system_owner'])
    ->prefix('system-owner')
    ->group(function () {
        foreach ([
            'theme-presets',
            'header-templates',
            'footer-templates',
        ] as $templateType) {
            Route::get($templateType, [MasterTemplateController::class, 'index'])
                ->defaults('templateType', $templateType);
            Route::post($templateType, [MasterTemplateController::class, 'store'])
                ->defaults('templateType', $templateType);
            Route::put($templateType.'/{id}', [MasterTemplateController::class, 'update'])
                ->whereNumber('id')
                ->defaults('templateType', $templateType);
            Route::patch($templateType.'/{id}/activation', [MasterTemplateController::class, 'setActivation'])
                ->whereNumber('id')
                ->defaults('templateType', $templateType);
            Route::delete($templateType.'/{id}', [MasterTemplateController::class, 'destroy'])
                ->whereNumber('id')
                ->defaults('templateType', $templateType);
        }
    });

Route::get('/user', function (Request $request) {
    return $request->user()->load('role:id,name');
})->middleware('auth:sanctum');
