<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\ShareDeviceController;
use App\Support\Device;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;

/**
 * The browsers signed in to the player's account, and signing them out.
 */
class SessionController extends Controller
{
    public function index(Request $request): Response
    {
        $current = $request->session()->getId();

        return Inertia::render('Settings/Sessions', [
            // Only the database driver keeps a list of sessions to show.
            'supported' => config('session.driver') === 'database',
            'sessions' => config('session.driver') !== 'database' ? [] : DB::table('sessions')
                ->where('user_id', $request->user()->id)
                ->orderByDesc('last_activity')
                ->get()
                ->map(fn (object $session) => [
                    'id' => $session->id,
                    'device' => Device::describe($session->user_agent),
                    'ip' => $session->ip_address,
                    'last_active' => Carbon::createFromTimestamp($session->last_activity)->toIso8601String(),
                    'current' => $session->id === $current,
                ]),
            // Apps signed in with the device login, such as the desktop app or Borea: no browser
            // session, but an access token, renewed with its refresh token while that is valid.
            'apps' => Passport::token()->newQuery()
                ->with('client')
                ->where('user_id', $request->user()->id)
                ->where('revoked', false)
                ->where(fn ($query) => $query->where('expires_at', '>', now())
                    ->orWhereHas('refreshToken', fn ($refresh) => $refresh->where('revoked', false)->where('expires_at', '>', now())))
                ->latest()
                ->get()
                ->map(fn (Token $token) => [
                    'id' => $token->getKey(),
                    'name' => Str::after((string) $token->client?->name, ShareDeviceController::PREFIX),
                    'signed_in' => $token->created_at?->toIso8601String(),
                ]),
        ]);
    }

    /**
     * Signs an app out: its access token and the refresh token that would renew it stop working.
     */
    public function destroyApp(Request $request, string $id): RedirectResponse
    {
        $token = Passport::token()->newQuery()->where('user_id', $request->user()->id)->findOrFail($id);
        $token->revoke();
        $token->refreshToken?->revoke();
        Inertia::flash('status', __('Signed out of :app.', ['app' => Str::after((string) $token->client?->name, ShareDeviceController::PREFIX)]));

        return back();
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        abort_if($id === $request->session()->getId(), 422);

        DB::table('sessions')->where('id', $id)->where('user_id', $request->user()->id)->delete();
        Inertia::flash('status', __('Signed out of that session.'));

        return back();
    }

    /**
     * Signs out every other browser: their sessions go, and a new remember token stops their
     * "remember me" cookies from signing them back in. This browser gets a fresh cookie.
     */
    public function destroyOthers(Request $request): RedirectResponse
    {
        $user = $request->user();

        DB::table('sessions')->where('user_id', $user->id)->where('id', '!=', $request->session()->getId())->delete();
        $user->setRememberToken(Str::random(60));
        $user->save();
        Auth::login($user, remember: true);

        Inertia::flash('status', __('Signed out of every other session.'));

        return back();
    }
}
