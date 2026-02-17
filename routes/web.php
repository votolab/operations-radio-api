<?php

use Illuminate\Support\Facades\Route;

$serveOpenApi = static function () {
    $path = resource_path('openapi/or.json');

    if (! is_file($path)) {
        abort(404);
    }

    return response()->file($path, [
        'Content-Type' => 'application/json',
        'Cache-Control' => 'public, max-age=300',
    ]);
};

Route::get('/or', $serveOpenApi);
Route::get('/or/', $serveOpenApi);

Route::any('/', function () {
    abort(404);
});
