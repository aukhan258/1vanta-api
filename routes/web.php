<?php

use App\Http\Controllers\Api\WebsiteContentToolsController;
use App\Http\Controllers\PublicWebsiteController;
use Illuminate\Support\Facades\Route;

Route::get('/sitemap.xml', [WebsiteContentToolsController::class, 'hostSitemap']);
Route::get('/llms.txt', [WebsiteContentToolsController::class, 'hostLlmsTxt']);

Route::get('/{path?}', PublicWebsiteController::class)->where('path', '.*');
