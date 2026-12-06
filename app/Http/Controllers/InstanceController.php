<?php

namespace App\Http\Controllers;

use App\Models\SyncedInstance;
use App\Support\ContentIndex;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The instances the desktop app keeps on the player's account, to see, share and delete on the
 * site too. A shared one gets a public page with its mods and loader; its game settings and
 * launch arguments stay private.
 */
class InstanceController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('Settings/Instances', [
            'instances' => SyncedInstance::where('user_id', $request->user()->id)->orderBy('name')->get()
                ->map(function (SyncedInstance $instance) {
                    $mods = $instance->mods();

                    return [
                        'id' => $instance->id,
                        'name' => $instance->name,
                        'updated_at' => $instance->updated_at?->toIso8601String(),
                        'mods' => count($mods),
                        'enabled' => count(array_filter($mods, fn (array $mod) => $mod['enabled'])),
                        'loader' => $instance->loader(),
                        'size' => strlen($instance->data),
                        'shared_url' => $instance->share_slug !== null ? route('instances.show', $instance->share_slug) : null,
                    ];
                }),
        ]);
    }

    public function destroy(Request $request, SyncedInstance $instance): RedirectResponse
    {
        $this->own($request, $instance)->delete();
        Inertia::flash('status', __('Deleted :name.', ['name' => $instance->name]));

        return back();
    }

    /**
     * Shares the instance: its mods and loader get a public page at a link nobody can guess.
     */
    public function share(Request $request, SyncedInstance $instance): RedirectResponse
    {
        $this->own($request, $instance)->forceFill(['share_slug' => $instance->share_slug ?? Str::random(24)])->save();
        Inertia::flash('status', __('Shared :name. Anyone with its link can see its mods.', ['name' => $instance->name]));

        return back();
    }

    /**
     * Stops sharing: the link stops working, and sharing again makes a new one.
     */
    public function unshare(Request $request, SyncedInstance $instance): RedirectResponse
    {
        $this->own($request, $instance)->forceFill(['share_slug' => null])->save();
        Inertia::flash('status', __('Stopped sharing :name.', ['name' => $instance->name]));

        return back();
    }

    /**
     * A shared instance's public page: its mods at their versions, with what the index says of
     * each, and its loader.
     */
    public function show(Request $request, string $slug): Response
    {
        $instance = SyncedInstance::with('user')->where('share_slug', $slug)->firstOrFail();
        $listings = collect(ContentIndex::snapshot()['listings'])->keyBy('id');
        $mods = collect($instance->mods());

        return Inertia::render('Instances/Show', [
            'instance' => [
                'name' => $instance->name,
                'owner' => $instance->user?->name,
                'updated_at' => $instance->updated_at?->toIso8601String(),
                'loader' => $instance->loader(),
                'loader_version' => $instance->loaderVersion(),
                'mods' => $mods->map(function (array $mod) use ($listings) {
                    $listing = $listings[$mod['id']] ?? null;
                    $newest = collect($listing['releases'] ?? [])->where('release_status', 'stable')->pluck('version')->first();

                    return [
                        ...$mod,
                        'listed' => $listing !== null,
                        'name' => $listing['authored']['name'] ?? $mod['id'],
                        'icon' => $listing['authored']['images']['icon']['url'] ?? null,
                        // The newest stable release, when it is not the one the instance has.
                        'newer' => $newest !== null && $newest !== $mod['version'] ? $newest : null,
                    ];
                })->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values(),
            ],
            'owns' => $request->user()?->id === $instance->user_id,
            'slug' => $slug,
        ]);
    }

    private function own(Request $request, SyncedInstance $instance): SyncedInstance
    {
        abort_unless($instance->user_id === $request->user()->id, 404);

        return $instance;
    }
}
