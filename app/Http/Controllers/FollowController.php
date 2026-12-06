<?php

namespace App\Http\Controllers;

use App\Models\Follow;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FollowController extends Controller
{
    /**
     * Follows a mod, vehicle or save, or stops following it.
     */
    public function toggle(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'kind' => ['required', Rule::in(Follow::KINDS)],
            'id' => ['required', 'string', 'max:64'],
        ]);
        $follow = $request->user()->follows()->where('kind', $validated['kind'])->where('listing_id', $validated['id'])->first();

        if ($follow !== null) {
            $follow->delete();

            return back();
        }

        Follow::start($request->user(), $validated['kind'], $validated['id']);

        return back();
    }
}
