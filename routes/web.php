<?php

use App\Http\Controllers\FindingController;
use App\Http\Controllers\LibraryController;
use App\Http\Controllers\LiveController;
use App\Http\Controllers\LoginController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RunController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/login', fn () => Inertia::render('Login'))->name('login');
Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:5,1');
Route::middleware(['auth', 'throttle:300,1'])->group(function () {
    Route::post('/logout', [LoginController::class, 'logout']);
    Route::get('/', fn () => Inertia::render('Studio'))->name('home');
    Route::get('/library', [LibraryController::class, 'index']);
    Route::post('/films', [LibraryController::class, 'film']);
    Route::delete('/films/{film}', [LibraryController::class, 'delete'])->can('access', 'film');
    Route::post('/films/{film}/versions', [LibraryController::class, 'version'])->can('access', 'film');
    Route::get('/versions/{version}/report', ReportController::class)->can('access', 'version');
    Route::post('/versions/{version}/clips', [LibraryController::class, 'clip'])->can('access', 'version');
    Route::post('/clips/{clip}/runs', [RunController::class, 'draft'])->can('access', 'clip');
    Route::patch('/findings/{finding}', [FindingController::class, 'update'])->can('access', 'finding');
    Route::prefix('/runs/{run}')->middleware('can:access,run')->group(function () {
        Route::get('/', [RunController::class, 'show']);
        Route::post('/start', [RunController::class, 'start']);
        Route::get('/pairs', [FindingController::class, 'pairs']);
        Route::post('/findings', [FindingController::class, 'store']);
        Route::post('/connect', [LiveController::class, 'connect'])->middleware('throttle:6,1,live');
        Route::post('/observation', [LiveController::class, 'observation']);
        Route::post('/events', [RunController::class, 'events']);
        Route::post('/finish',[RunController::class, 'finish']);
    });
});
