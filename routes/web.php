<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AdminShareController;
use App\Http\Controllers\CommentController;
use App\Http\Controllers\DesktopAppController;
use App\Http\Controllers\DigestController;
use App\Http\Controllers\DiscordAuthController;
use App\Http\Controllers\FeedController;
use App\Http\Controllers\FollowController;
use App\Http\Controllers\GitHubAuthController;
use App\Http\Controllers\GitHubWebhookController;
use App\Http\Controllers\InstanceController;
use App\Http\Controllers\LegalController;
use App\Http\Controllers\ListingController;
use App\Http\Controllers\ModController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PackController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\ShareController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\TranslationController;
use Illuminate\Support\Facades\Route;

Route::get('/', [ModController::class, 'home'])->name('home');
Route::get('/mods', [ModController::class, 'index'])->name('mods.index');
Route::get('/mods/{id}', [ModController::class, 'show'])->name('mods.show');
// Mod packs from the content index: sets of mods at pinned versions.
Route::get('/packs', [PackController::class, 'index'])->name('packs.index');
// Before /packs/{id}, which would take their names as ids. Making a pack opens a pull request from the player's GitHub account.
Route::middleware('auth')->group(function () {
    Route::get('/packs/create', [PackController::class, 'create'])->name('packs.create');
    Route::get('/packs/check', [PackController::class, 'check'])->middleware('throttle:60,1')->name('packs.check');
    Route::post('/packs', [PackController::class, 'store'])->name('packs.store');
    Route::get('/packs/{id}/new-version', [PackController::class, 'newVersion'])->name('packs.new-version');
});
Route::get('/packs/{id}', [PackController::class, 'show'])->name('packs.show');
// A desktop app instance its player shares, at a link nobody can guess.
Route::get('/instances/{slug}', [InstanceController::class, 'show'])->where('slug', '[A-Za-z0-9]{24}')->name('instances.show');
// The ksamods desktop app: what it does, and its downloads.
Route::get('/app', DesktopAppController::class)->name('desktop-app');
Route::get('/privacy', [LegalController::class, 'privacy'])->name('privacy');
Route::get('/terms', [LegalController::class, 'terms'])->name('terms');
Route::get('/sitemap.xml', SitemapController::class)->name('sitemap');

// Atom and RSS feeds of new releases.
Route::prefix('feeds')->name('feeds.')->whereIn('format', ['atom', 'rss'])->group(function () {
    Route::get('/mods.{format}', [FeedController::class, 'mods'])->name('mods');
    Route::get('/mods/{id}.{format}', [FeedController::class, 'mod'])->where('id', '[A-Za-z0-9._-]+')->name('mod');
    Route::get('/shares.{format}', [FeedController::class, 'shares'])->name('shares');
});

// Vehicles and saves, shared through ksamods.gg as a share host (RFC 0094).
Route::get('/policy', [ShareController::class, 'policy'])->name('policy');
Route::get('/{types}', [ShareController::class, 'index'])->whereIn('types', ['vehicles', 'saves'])->name('shares.index');
Route::get('/{types}/{id}', [ShareController::class, 'show'])->whereIn('types', ['vehicles', 'saves'])->name('shares.show');
// The site's language, and its community translation.
Route::post('/locale', [TranslationController::class, 'switch'])->name('locale');
Route::get('/translate', [TranslationController::class, 'index'])->name('translate.index');
Route::get('/translate/{code}', [TranslationController::class, 'show'])->name('translate.show');
Route::middleware(['auth', 'throttle:social'])->group(function () {
    Route::post('/translate', [TranslationController::class, 'requestLanguage'])->name('translate.request');
    Route::post('/translate/{code}', [TranslationController::class, 'suggest'])->name('translate.suggest');
    Route::post('/translations/{translation}/vote', [TranslationController::class, 'vote'])->name('translate.vote');
    Route::delete('/translations/{translation}', [TranslationController::class, 'destroy'])->name('translate.destroy');
    Route::post('/languages/{language:code}/approve', [TranslationController::class, 'approve'])->middleware('can:administer')->name('translate.approve');
    Route::delete('/languages/{language:code}', [TranslationController::class, 'destroyLanguage'])->middleware('can:administer')->name('translate.destroy-language');
});
// Public profiles, for players who turned theirs on.
Route::get('/u/{username}', [ProfileController::class, 'show'])->name('profiles.show');
// From emails, so without signing in: signed links instead.
Route::get('/digest/confirm/{user}', [DigestController::class, 'confirm'])->middleware('signed')->name('digest.confirm');
Route::match(['get', 'post'], '/digest/unsubscribe/{user}', [DigestController::class, 'unsubscribe'])->middleware('signed')->name('digest.unsubscribe');
// The GitHub App's webhook, signed with its secret.
Route::post('/github/webhook', GitHubWebhookController::class)->name('github.webhook');
// A release's url in the release list lives in routes/files.php, outside the web group.

Route::middleware('guest')->group(function () {
    Route::inertia('/login', 'Auth/Login')->name('login');
    Route::get('/auth/github', [GitHubAuthController::class, 'redirect'])->name('github.login');
    Route::get('/auth/discord', [DiscordAuthController::class, 'redirect'])->name('discord.login');
});

// Both signing in and linking come back here, so these take guests and signed-in users alike.
Route::get('/auth/github/callback', [GitHubAuthController::class, 'callback']);
Route::get('/auth/discord/callback', [DiscordAuthController::class, 'callback']);

Route::middleware('auth')->group(function () {
    Route::get('/my-mods', [ModController::class, 'mine'])->name('mods.mine');
    Route::get('/settings/accounts', [AccountController::class, 'show'])->name('accounts');
    Route::get('/settings/sessions', [SessionController::class, 'index'])->name('settings.sessions');
    Route::delete('/settings/sessions', [SessionController::class, 'destroyOthers'])->name('settings.sessions.destroy-others');
    Route::delete('/settings/sessions/{id}', [SessionController::class, 'destroy'])->name('settings.sessions.destroy');
    Route::delete('/settings/apps/{id}', [SessionController::class, 'destroyApp'])->name('settings.apps.destroy');
    Route::get('/settings/instances', [InstanceController::class, 'index'])->name('settings.instances');
    Route::delete('/settings/instances/{instance}', [InstanceController::class, 'destroy'])->name('settings.instances.destroy');
    Route::post('/settings/instances/{instance}/share', [InstanceController::class, 'share'])->name('settings.instances.share');
    Route::delete('/settings/instances/{instance}/share', [InstanceController::class, 'unshare'])->name('settings.instances.unshare');
    Route::get('/settings/profile', [ProfileController::class, 'edit'])->name('settings.profile');
    Route::put('/settings/profile', [ProfileController::class, 'update'])->middleware('throttle:social')->name('settings.profile.update');
    Route::get('/settings/notifications', [DigestController::class, 'show'])->name('settings.notifications');
    Route::put('/settings/notifications', [DigestController::class, 'update'])->middleware('throttle:social')->name('settings.notifications.update');
    Route::post('/follows', [FollowController::class, 'toggle'])->middleware('throttle:social')->name('follows.toggle');
    Route::delete('/settings/accounts/{provider}', [AccountController::class, 'unlink'])->name('accounts.unlink');
    Route::delete('/settings/account', [AccountController::class, 'destroy'])->name('account.destroy');
    Route::get('/auth/github/link', [GitHubAuthController::class, 'link'])->name('github.link');
    Route::get('/auth/discord/link', [DiscordAuthController::class, 'link'])->name('discord.link');
    Route::get('/auth/github/pull-requests', [GitHubAuthController::class, 'authorizePullRequests'])->name('github.pull-requests');
    Route::get('/listings/create', [ListingController::class, 'create'])->name('listings.create');
    Route::post('/listings', [ListingController::class, 'store'])->name('listings.store');
    Route::get('/mods/{id}/edit', [ListingController::class, 'edit'])->name('listings.edit');
    Route::put('/mods/{id}', [ListingController::class, 'update'])->name('listings.update');
    Route::post('/logout', [GitHubAuthController::class, 'logout'])->name('logout');
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications');
    Route::post('/notifications/read', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::get('/notifications/{id}', [NotificationController::class, 'open'])->name('notifications.open');
    Route::get('/share', [ShareController::class, 'create'])->name('shares.create');
    Route::post('/share', [ShareController::class, 'upload'])->middleware('throttle:share-uploads')->name('shares.upload');
    Route::get('/share/uploads/{upload}', [ShareController::class, 'review'])->name('shares.review');
    Route::post('/share/uploads/{upload}/publish', [ShareController::class, 'publish'])->middleware('throttle:share-uploads')->name('shares.publish');
    Route::post('/share/releases/{release}/take-down', [ShareController::class, 'takeDown'])->name('shares.take-down');
    Route::get('/{types}/{id}/edit', [ShareController::class, 'edit'])->whereIn('types', ['vehicles', 'saves'])->name('shares.edit');
    Route::put('/{types}/{id}', [ShareController::class, 'update'])->whereIn('types', ['vehicles', 'saves'])->name('shares.update');
    Route::delete('/{types}/{id}', [ShareController::class, 'destroy'])->whereIn('types', ['vehicles', 'saves'])->name('shares.destroy');
    Route::post('/{types}/{id}/images', [ShareController::class, 'storeImages'])->whereIn('types', ['vehicles', 'saves'])->middleware('throttle:share-uploads')->name('shares.images.store');
    Route::delete('/share/images/{image}', [ShareController::class, 'destroyImage'])->name('shares.images.destroy');
    Route::post('/share/images/{image}/cover', [ShareController::class, 'coverImage'])->name('shares.images.cover');

    Route::middleware('throttle:social')->group(function () {
        Route::put('/mods/{id}/review', [ReviewController::class, 'save'])->name('reviews.save');
        Route::delete('/reviews/{review}', [ReviewController::class, 'destroy'])->name('reviews.destroy');
        Route::post('/mods/{id}/comments', [CommentController::class, 'store'])->name('comments.store');
        Route::patch('/comments/{comment}', [CommentController::class, 'update'])->name('comments.update');
        Route::delete('/comments/{comment}', [CommentController::class, 'destroy'])->name('comments.destroy');
        Route::post('/reports', [ReportController::class, 'store'])->name('reports.store');
    });

    // The admin panel: moderators and admins. Changing roles is for admins alone.
    Route::prefix('admin')->name('admin.')->middleware('can:moderate')->group(function () {
        Route::get('/', [AdminController::class, 'dashboard'])->name('dashboard');
        Route::post('/content-index/refresh', [AdminController::class, 'refreshIndex'])->name('refresh-index');
        Route::get('/reports', [AdminController::class, 'reports'])->name('reports');
        Route::patch('/reports/{report}/resolve', [AdminController::class, 'resolveReport'])->name('reports.resolve');
        Route::get('/users', [AdminController::class, 'users'])->name('users');
        Route::patch('/users/{user}/role', [AdminController::class, 'updateRole'])->middleware('can:administer')->name('users.role');

        // The share host's health, for admins.
        Route::prefix('shares')->name('shares.')->middleware('can:administer')->group(function () {
            Route::get('/', [AdminShareController::class, 'index'])->name('index');
            Route::post('/jobs/{uuid}/retry', [AdminShareController::class, 'retryJob'])->name('jobs.retry');
            Route::delete('/jobs/{uuid}', [AdminShareController::class, 'forgetJob'])->name('jobs.forget');
            Route::post('/releases/{release}/mirror', [AdminShareController::class, 'mirror'])->name('mirror');
            Route::post('/downloads', [AdminShareController::class, 'publishDownloads'])->name('downloads');
            Route::post('/{share}/propose', [AdminShareController::class, 'propose'])->name('propose');
            Route::delete('/{share}', [AdminShareController::class, 'purge'])->name('purge');
        });
        Route::get('/{type}', [AdminController::class, 'posts'])->whereIn('type', ['reviews', 'comments'])->name('posts');
    });
});
