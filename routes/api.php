<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\CallController;

Route::prefix('or/v1')->middleware(['or.log', 'or.auth'])->group(function () {
    Route::get('/calls', [CallController::class, 'index']);
    Route::get('/calls/{call}/audio', [CallController::class, 'downloadAudio']);
});
