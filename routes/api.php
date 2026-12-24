<?php

use App\Http\Controllers\Api\ActivityController;
use App\Http\Controllers\Api\ExtensionPairingController;
use App\Http\Controllers\Api\HeartbeatController;
use App\Http\Controllers\Api\IdleDecisionController;
use App\Http\Controllers\Api\ScreenshotController;
use App\Http\Controllers\Api\TimerController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Timer extension API (Phase 11, docs/extension-api.md §2)
|--------------------------------------------------------------------------
|
| The only `/api/*` routes there are. Bearer tokens (Sanctum) carrying the three timer
| abilities, for remote timer users only; anything unlisted here is a 404.
*/

Route::post('/extension/exchange', [ExtensionPairingController::class, 'exchange'])
    ->middleware('throttle:5,1')
    ->name('api.extension.exchange');

Route::middleware(['auth:sanctum', 'remote-timer'])->group(function (): void {
    Route::post('/extension/disconnect', [ExtensionPairingController::class, 'disconnect'])
        ->middleware('abilities:timer:track')
        ->name('api.extension.disconnect');

    Route::get('/timer/state', [TimerController::class, 'state'])
        ->middleware('abilities:timer:track')
        ->name('api.timer.state');
    Route::get('/timer/tasks', [TimerController::class, 'tasks'])
        ->middleware('abilities:timer:read-tasks')
        ->name('api.timer.tasks');
    Route::get('/timer/week', [TimerController::class, 'week'])
        ->middleware('abilities:timer:track')
        ->name('api.timer.week');
    Route::post('/timer/start', [TimerController::class, 'start'])
        ->middleware('abilities:timer:track')
        ->name('api.timer.start');
    Route::post('/timer/pause', [TimerController::class, 'pause'])
        ->middleware('abilities:timer:track')
        ->name('api.timer.pause');
    Route::post('/timer/resume', [TimerController::class, 'resume'])
        ->middleware('abilities:timer:track')
        ->name('api.timer.resume');
    Route::post('/timer/stop', [TimerController::class, 'stop'])
        ->middleware('abilities:timer:track')
        ->name('api.timer.stop');
    Route::post('/timer/entries', [TimerController::class, 'addTime'])
        ->middleware('abilities:timer:track')
        ->name('api.timer.entries');
    Route::post('/timer/heartbeat', HeartbeatController::class)
        ->middleware('abilities:timer:heartbeat')
        ->name('api.timer.heartbeat');
    // The Windows app's Activity tab, and deleting a program or website from it (decision 13-13).
    Route::get('/timer/activity', [ActivityController::class, 'show'])
        ->middleware('abilities:timer:track')
        ->name('api.timer.activity');
    Route::post('/timer/activity/delete', [ActivityController::class, 'destroy'])
        ->middleware(['abilities:timer:track', 'throttle:60,1'])
        ->name('api.timer.activity.delete');
    // The Windows app's screenshots (decision 13-11): the person is told first, then about three an hour.
    Route::post('/timer/screenshots/notice', [ScreenshotController::class, 'notice'])
        ->middleware('abilities:timer:track')
        ->name('api.timer.screenshots.notice');
    Route::post('/timer/screenshots', [ScreenshotController::class, 'store'])
        ->middleware(['abilities:timer:track', 'throttle:20,1'])
        ->name('api.timer.screenshots.store');
    Route::post('/timer/idle-decision', IdleDecisionController::class)
        ->middleware('abilities:timer:track')
        ->name('api.timer.idle-decision');
});
