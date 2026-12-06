<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PackController;
use App\Models\Follow;
use App\Models\Review;
use App\Models\Share;
use App\Models\SyncedInstance;
use App\Support\ContentIndex;
use App\Support\ModSocial;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Events\BroadcastNotificationCreated;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The ksamods-desktop app's own API at /api/app/v1/, beside the share host's: ratings, the
 * player's reviews, follows and notifications, instances kept on the account, packs, and the
 * anonymous crash hints. The app signs in with the share host's device flow; the same token works.
 */
class DesktopController extends Controller
{
    /** Instances one account keeps. */
    private const INSTANCES = 50;

    /** The largest instance, as stored JSON. */
    private const INSTANCE_BYTES = 512 * 1024;

    /**
     * Every rated mod's average and count, as on the site. No sign-in.
     */
    public function ratings(): JsonResponse
    {
        return response()->json(ModSocial::ratings());
    }

    /**
     * Notes that a launch failed and the app blamed this mod. No sign-in and nothing about the
     * player: the mod, its version, the game's version and the other mods that were on.
     */
    public function crashHint(Request $request): Response
    {
        $validated = $request->validate([
            'mod' => ['required', 'string', 'max:64'],
            'version' => ['required', 'string', 'max:64'],
            'game_version' => ['nullable', 'string', 'max:64'],
            'alongside' => ['present', 'array', 'max:300'],
            'alongside.*' => ['string', 'max:130'],
        ]);
        abort_unless(ContentIndex::has($validated['mod']), 404, 'No mod with that id.');

        DB::table('crash_hints')->insert([
            'listing_id' => $validated['mod'],
            'version' => $validated['version'],
            'game_version' => $validated['game_version'] ?? null,
            'alongside' => json_encode(array_values($validated['alongside'])),
            // A hash that changes daily: it counts different reporters, and leads back to nobody.
            'reporter' => hash_hmac('sha256', Share::downloader((string) $request->ip()).'|'.now()->toDateString(), (string) config('app.key')),
            'created_at' => now(),
        ]);

        return response()->noContent();
    }

    /**
     * The signed-in player, and whether they can publish packs (GitHub connected with access to
     * public repositories).
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'name' => $user->name,
            'can_publish_packs' => $user->canOpenPullRequests(),
        ]);
    }

    /**
     * The player's own ratings and reviews, by mod id.
     */
    public function reviews(Request $request): JsonResponse
    {
        return response()->json((object) $request->user()->reviews()->get()
            ->mapWithKeys(fn (Review $review) => [$review->listing_id => ['rating' => $review->rating, 'body' => $review->body]])
            ->all());
    }

    /**
     * Rates a mod, with an optional review; replaces the player's earlier one.
     */
    public function review(Request $request, string $id): JsonResponse
    {
        abort_unless(ContentIndex::has($id), 404, 'No mod with that id.');
        $validated = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'body' => ['nullable', 'string', 'max:2000'],
        ]);

        $review = Review::where('user_id', $request->user()->id)->where('listing_id', $id)->firstOrNew();
        $review->forceFill(['user_id' => $request->user()->id, 'listing_id' => $id])
            ->fill(['rating' => $validated['rating'], 'body' => $validated['body'] ?? null])
            ->save();

        return response()->json(['rating' => $review->rating, 'body' => $review->body]);
    }

    public function unreview(Request $request, string $id): Response
    {
        $request->user()->reviews()->where('listing_id', $id)->delete();

        return response()->noContent();
    }

    /**
     * What the player follows.
     */
    public function follows(Request $request): JsonResponse
    {
        return response()->json($request->user()->follows()->orderBy('id')->get()
            ->map(fn (Follow $follow) => ['kind' => $follow->kind, 'id' => $follow->listing_id]));
    }

    /**
     * @param  'mod'|'vehicle'|'save'  $kind  The route allows only these.
     */
    public function follow(Request $request, string $kind, string $id): Response
    {
        Follow::start($request->user(), $kind, $id);

        return response()->noContent();
    }

    public function unfollow(Request $request, string $kind, string $id): Response
    {
        $request->user()->follows()->where('kind', $kind)->where('listing_id', $id)->delete();

        return response()->noContent();
    }

    /**
     * The player's newest notifications, as in the bell. `url` opens one on the site.
     */
    public function notifications(Request $request): JsonResponse
    {
        return response()->json($request->user()->notifications()->latest()->limit(50)->get()
            ->map(fn (DatabaseNotification $notification) => [
                'id' => $notification->id,
                'data' => $notification->data,
                'read' => $notification->read_at !== null,
                'created_at' => $notification->created_at?->toIso8601String(),
                'url' => route('notifications.open', $notification->id),
            ]));
    }

    public function readNotifications(Request $request): Response
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->noContent();
    }

    /**
     * The instances kept on the account, without their contents.
     */
    public function instances(Request $request): JsonResponse
    {
        return response()->json(SyncedInstance::where('user_id', $request->user()->id)->orderBy('name')->get()
            ->map(fn (SyncedInstance $instance) => ['name' => $instance->name, 'updated_at' => $instance->updated_at?->toIso8601String(), 'shared' => $instance->share_slug]));
    }

    public function instance(Request $request, string $name): JsonResponse
    {
        $instance = SyncedInstance::where('user_id', $request->user()->id)->where('name', $name)->firstOrFail();

        return response()->json([
            'name' => $instance->name,
            'updated_at' => $instance->updated_at?->toIso8601String(),
            'data' => json_decode($instance->data),
        ]);
    }

    /**
     * Keeps an instance on the account, replacing the one with that name. `data` is a JSON
     * object sent as a string, so it comes back exactly as it went in.
     */
    public function keepInstance(Request $request, string $name): JsonResponse
    {
        $request->validate(['data' => ['required', 'string', 'json', 'max:'.self::INSTANCE_BYTES]], [
            'data.max' => 'The instance is larger than 512 KB.',
        ]);
        $data = $request->string('data')->value();

        if (! json_decode($data) instanceof \stdClass) {
            throw ValidationException::withMessages(['data' => 'The instance must be a JSON object.']);
        }

        $kept = SyncedInstance::where('user_id', $request->user()->id);

        if (! $kept->clone()->where('name', $name)->exists() && $kept->count() >= self::INSTANCES) {
            throw ValidationException::withMessages(['name' => 'An account keeps at most '.self::INSTANCES.' instances. Delete one first.']);
        }

        $instance = SyncedInstance::updateOrCreate(['user_id' => $request->user()->id, 'name' => $name], ['data' => $data]);
        $instance->touch();

        return response()->json(['name' => $instance->name, 'updated_at' => $instance->updated_at?->toIso8601String()]);
    }

    public function forgetInstance(Request $request, string $name): Response
    {
        SyncedInstance::where('user_id', $request->user()->id)->where('name', $name)->delete();

        return response()->noContent();
    }

    /**
     * Shares a kept instance: its mods and loader get a public page, and other players' apps can
     * set it up from its id. Sharing again keeps the same id.
     */
    public function shareInstance(Request $request, string $name): JsonResponse
    {
        $instance = SyncedInstance::where('user_id', $request->user()->id)->where('name', $name)->firstOrFail();
        $instance->forceFill(['share_slug' => $instance->share_slug ?? Str::random(24)])->save();

        return response()->json(['id' => $instance->share_slug, 'url' => route('instances.show', $instance->share_slug)]);
    }

    /**
     * Stops sharing: the id and its page stop working, and sharing again makes a new one.
     */
    public function unshareInstance(Request $request, string $name): Response
    {
        SyncedInstance::where('user_id', $request->user()->id)->where('name', $name)->update(['share_slug' => null]);

        return response()->noContent();
    }

    /**
     * A shared instance, for any player's app to set up. No sign-in. Its game settings and launch
     * arguments stay with its owner: only its mods, loader and profiles.
     */
    public function sharedInstance(string $id): JsonResponse
    {
        $instance = SyncedInstance::with('user')->where('share_slug', $id)->firstOrFail();
        // Decoded as objects, so an empty {} (no profiles, a profile without mods) stays {}.
        $data = json_decode($instance->data);
        $kept = (object) [];

        foreach (['format', 'mods', 'loader', 'profiles'] as $key) {
            if ($data instanceof \stdClass && property_exists($data, $key)) {
                $kept->{$key} = $data->{$key};
            }
        }

        return response()->json([
            'name' => $instance->name,
            'owner' => $instance->user?->name,
            'updated_at' => $instance->updated_at?->toIso8601String(),
            'url' => route('instances.show', $id),
            'data' => $kept,
        ]);
    }

    /**
     * Where the app listens for the player's notifications as they happen, as the site's bell does:
     * Reverb (the Pusher protocol), on a private channel the app authorizes with broadcasting/auth.
     */
    public function realtime(Request $request): JsonResponse
    {
        $options = config('broadcasting.connections.reverb.options');

        return response()->json([
            'key' => config('broadcasting.connections.reverb.key'),
            'host' => $options['host'] ?? null,
            'port' => (int) ($options['port'] ?? 443),
            'scheme' => $options['scheme'] ?? 'https',
            'auth_endpoint' => route('desktop.broadcasting.auth'),
            'channel' => 'private-App.Models.User.'.$request->user()->id,
            'event' => BroadcastNotificationCreated::class,
        ]);
    }

    /**
     * Authorizes the app's subscription to the player's private channel with its bearer token, as
     * a browser does with its session at /broadcasting/auth.
     */
    public function broadcastingAuth(Request $request): mixed
    {
        return Broadcast::auth($request);
    }

    /**
     * Publishes a pack, or with `of` its next version, as the site's form does: the same fields
     * and checks, and a pull request on the index under the player's GitHub account.
     */
    public function publishPack(Request $request, PackController $packs): JsonResponse
    {
        return response()->json(['pull_request' => $packs->submit($request)], 201);
    }
}
