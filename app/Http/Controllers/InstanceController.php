<?php

namespace App\Http\Controllers;

use App\Models\SyncedInstance;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The instances the desktop app keeps on the player's account, to see and delete on the site too.
 * The app sends each as its own JSON; the page reads only what a list needs from it.
 */
class InstanceController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('Settings/Instances', [
            'instances' => SyncedInstance::where('user_id', $request->user()->id)->orderBy('name')->get()
                ->map(function (SyncedInstance $instance) {
                    $data = json_decode($instance->data, true);
                    $mods = is_array($data['mods'] ?? null) ? $data['mods'] : [];
                    $loader = $data['loader'] ?? null;

                    return [
                        'id' => $instance->id,
                        'name' => $instance->name,
                        'updated_at' => $instance->updated_at?->toIso8601String(),
                        'mods' => count($mods),
                        'enabled' => count(array_filter($mods, fn ($mod) => ! is_array($mod) || ($mod['enabled'] ?? true) !== false)),
                        // A loader as its id, or as an object with one, such as {"id": "StarMap"}.
                        'loader' => is_string($loader) ? $loader : (is_array($loader) && is_string($loader['id'] ?? null) ? $loader['id'] : null),
                        'size' => strlen($instance->data),
                    ];
                }),
        ]);
    }

    public function destroy(Request $request, SyncedInstance $instance): RedirectResponse
    {
        abort_unless($instance->user_id === $request->user()->id, 404);
        $instance->delete();
        Inertia::flash('status', __('Deleted :name.', ['name' => $instance->name]));

        return back();
    }
}
