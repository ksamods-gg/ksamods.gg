<?php

use App\Models\SyncedInstance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->withoutVite());

// A sign-in of the device login, as Borea or the desktop app makes it, with its refresh token.
function appSignIn(User $user, string $id, array $access = [], array $refresh = []): void
{
    $client = Passport::client()->newQuery()->where('name', 'device:borea')->first()
        ?? app(ClientRepository::class)->createDeviceAuthorizationGrantClient('device:borea', confidential: false);

    Passport::token()->newQuery()->forceCreate([
        'id' => $id, 'user_id' => $user->id, 'client_id' => $client->getKey(), 'name' => null, 'scopes' => '[]',
        'revoked' => false, 'created_at' => now(), 'updated_at' => now(), 'expires_at' => now()->addDays(90), ...$access,
    ]);
    Passport::refreshToken()->newQuery()->forceCreate([
        'id' => "{$id}-refresh", 'access_token_id' => $id, 'revoked' => false, 'expires_at' => now()->addDays(180), ...$refresh,
    ]);
}

it('lists the apps signed in to the account, while either token still works', function () {
    $user = User::factory()->create();
    appSignIn($user, 'live');
    // Its access token ran out, but its refresh token renews it.
    appSignIn($user, 'renewable', ['expires_at' => now()->subDay()]);
    appSignIn($user, 'gone', ['expires_at' => now()->subDay()], ['expires_at' => now()->subDay()]);
    appSignIn($user, 'signed-out', ['revoked' => true]);
    appSignIn(User::factory()->create(), 'someone-else');

    $this->actingAs($user)->get(route('settings.sessions'))->assertInertia(fn (Assert $page) => $page
        ->where('apps', fn ($apps) => collect($apps)->pluck('id')->sort()->values()->all() === ['live', 'renewable'])
        ->where('apps.0.name', 'borea'));
});

it('signs an app out by revoking its tokens, and only the player\'s own', function () {
    $user = User::factory()->create();
    appSignIn($user, 'mine');
    appSignIn($other = User::factory()->create(), 'theirs');

    $this->actingAs($user)->delete(route('settings.apps.destroy', 'mine'))->assertRedirect();
    $this->actingAs($user)->delete(route('settings.apps.destroy', 'theirs'))->assertNotFound();

    expect(Passport::token()->newQuery()->find('mine')->revoked)->toBeTrue()
        ->and(Passport::refreshToken()->newQuery()->find('mine-refresh')->revoked)->toBeTrue()
        ->and(Passport::token()->newQuery()->find('theirs')->revoked)->toBeFalse();
});

it('shows the instances the desktop app keeps, and deletes only the player\'s own', function () {
    $user = User::factory()->create();
    $mine = SyncedInstance::create(['user_id' => $user->id, 'name' => 'My Career', 'data' => json_encode([
        'mods' => [['id' => 'Rockets', 'version' => '1.0.0'], ['id' => 'Wheels', 'version' => '0.3.0', 'enabled' => false]],
        'loader' => ['id' => 'StarMap'],
    ])]);
    $theirs = SyncedInstance::create(['user_id' => User::factory()->create()->id, 'name' => 'Other', 'data' => '{}']);

    $this->actingAs($user)->get(route('settings.instances'))->assertInertia(fn (Assert $page) => $page
        ->component('Settings/Instances')
        ->has('instances', 1)
        ->where('instances.0.name', 'My Career')
        ->where('instances.0.mods', 2)
        ->where('instances.0.enabled', 1)
        ->where('instances.0.loader', 'StarMap'));

    $this->actingAs($user)->delete(route('settings.instances.destroy', $theirs))->assertNotFound();
    $this->actingAs($user)->delete(route('settings.instances.destroy', $mine))->assertRedirect();

    expect(SyncedInstance::pluck('name')->all())->toBe(['Other']);
});
