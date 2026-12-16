<?php

declare(strict_types=1);

use App\Actions\Home;
use App\Actions\McpApi;
use App\Actions\PostsApi;
use App\Actions\WebAsset;
use Crab\Route;

// The web client, built by clients/web into public/.
Route::get('/', Home::class);
// The client's own pages, which it routes by path.
Route::get('/{page:(?:calendar|compose|posts|accounts)(?:/[^?#]*)?}', Home::class);
Route::get('/assets/{file}', WebAsset::class);

Route::post('/api/v1/mcp', McpApi::class);
Route::get('/api/v1/mcp', McpApi::class);
Route::delete('/api/v1/mcp', McpApi::class);

Route::get('/api/v1/accounts', [PostsApi::class, 'accounts']);
Route::post('/api/v1/accounts/{account}/check', [PostsApi::class, 'checkAccount']);
// Imports the account signed in on this site, beside the site's other accounts.
Route::put('/api/v1/accounts/{platform}', [PostsApi::class, 'importAccount']);
Route::patch('/api/v1/accounts/{account}', [PostsApi::class, 'changeAccount']);
Route::delete('/api/v1/accounts/{account}', [PostsApi::class, 'removeAccount']);
Route::put('/api/v1/groups/{name}', [PostsApi::class, 'saveGroup']);
Route::delete('/api/v1/groups/{name}', [PostsApi::class, 'removeGroup']);
Route::get('/api/v1/posts', [PostsApi::class, 'index']);
Route::post('/api/v1/posts', [PostsApi::class, 'store']);
Route::get('/api/v1/posts/{id}', [PostsApi::class, 'show']);
Route::put('/api/v1/posts/{id}', [PostsApi::class, 'update']);
Route::delete('/api/v1/posts/{id}', [PostsApi::class, 'destroy']);
Route::post('/api/v1/posts/{id}/publish', [PostsApi::class, 'publish']);
Route::post('/api/v1/posts/{id}/retry', [PostsApi::class, 'retry']);
Route::post('/api/v1/posts/{id}/schedule', [PostsApi::class, 'schedule']);
Route::get('/api/v1/media/{id}', [PostsApi::class, 'media']);
