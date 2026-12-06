<?php

use App\Http\Controllers\Api\DesktopController;
use App\Models\Follow;
use Illuminate\Support\Facades\Route;

/*
 * The ksamods-desktop app's own API, at https://ksamods.gg/api/app/v1/. Errors answer as
 * { "error", "message" }, like the share host's API.
 */
Route::get('/ratings', [DesktopController::class, 'ratings'])->middleware('throttle:desktop')->name('desktop.ratings');
Route::post('/crash-hints', [DesktopController::class, 'crashHint'])->middleware('throttle:crash-hints')->name('desktop.crash-hints');
Route::get('/shared-instances/{id}', [DesktopController::class, 'sharedInstance'])->where('id', '[A-Za-z0-9]{24}')->middleware('throttle:desktop')->name('desktop.shared-instances.show');

Route::middleware(['auth:api', 'throttle:desktop'])->group(function () {
    Route::get('/me', [DesktopController::class, 'me'])->name('desktop.me');

    Route::get('/reviews', [DesktopController::class, 'reviews'])->name('desktop.reviews');
    Route::put('/reviews/{id}', [DesktopController::class, 'review'])->name('desktop.reviews.save');
    Route::delete('/reviews/{id}', [DesktopController::class, 'unreview'])->name('desktop.reviews.destroy');

    Route::get('/follows', [DesktopController::class, 'follows'])->name('desktop.follows');
    Route::put('/follows/{kind}/{id}', [DesktopController::class, 'follow'])->whereIn('kind', Follow::KINDS)->name('desktop.follows.save');
    Route::delete('/follows/{kind}/{id}', [DesktopController::class, 'unfollow'])->whereIn('kind', Follow::KINDS)->name('desktop.follows.destroy');

    Route::get('/notifications', [DesktopController::class, 'notifications'])->name('desktop.notifications');
    Route::post('/notifications/read', [DesktopController::class, 'readNotifications'])->name('desktop.notifications.read');

    Route::get('/instances', [DesktopController::class, 'instances'])->name('desktop.instances');
    Route::get('/instances/{name}', [DesktopController::class, 'instance'])->where('name', '[^/]{1,100}')->name('desktop.instances.show');
    Route::put('/instances/{name}', [DesktopController::class, 'keepInstance'])->where('name', '[^/]{1,100}')->name('desktop.instances.save');
    Route::delete('/instances/{name}', [DesktopController::class, 'forgetInstance'])->where('name', '[^/]{1,100}')->name('desktop.instances.destroy');
    Route::post('/instances/{name}/share', [DesktopController::class, 'shareInstance'])->where('name', '[^/]{1,100}')->name('desktop.instances.share');
    Route::delete('/instances/{name}/share', [DesktopController::class, 'unshareInstance'])->where('name', '[^/]{1,100}')->name('desktop.instances.unshare');

    Route::get('/realtime', [DesktopController::class, 'realtime'])->name('desktop.realtime');
    Route::post('/broadcasting/auth', [DesktopController::class, 'broadcastingAuth'])->name('desktop.broadcasting.auth');

    Route::post('/packs', [DesktopController::class, 'publishPack'])->middleware('throttle:share-uploads')->name('desktop.packs');
});
