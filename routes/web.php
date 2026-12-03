<?php

use App\Http\Controllers\Api\WebsiteContentToolsController;
use Illuminate\Support\Facades\Route;

Route::get('/sitemap.xml', [WebsiteContentToolsController::class, 'hostSitemap']);
Route::get('/llms.txt', [WebsiteContentToolsController::class, 'hostLlmsTxt']);

Route::get('/', function () {
    return view('welcome');
});
