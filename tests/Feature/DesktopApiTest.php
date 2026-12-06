<?php

use App\Models\Review;
use App\Models\User;
use App\Notifications\SiteActivity;
use App\Support\ContentIndex;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Passport\Passport;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    Http::fake([ContentIndex::URL => Http::response(['tags' => ['mod' => []], 'listings' => array_map(fn (string $id) => [
        'id' => $id, 'published_at' => '2026-01-01T00:00:00Z', 'updated_at' => '2026-01-01T00:00:00Z',
        'authored' => ['type' => 'mod', 'name' => $id],
        'releases' => [['version' => '1.0.0', 'release_status' => 'stable', 'release_date' => '2026-01-01T00:00:00Z', 'download' => ['url' => 'https://example.com/x.zip']]],
    ], ['Rockets', 'Wings'])])]);
    ContentIndex::refresh();
});

it('needs a token for the player\'s own things, answering like the share API', function () {
    $this->getJson('/api/app/v1/me')->assertUnauthorized()->assertJson(['error' => 'unauthorized']);
    $this->getJson('/api/app/v1/ratings')->assertOk();
});

it('rates a mod, replaces the rating, and shows it in the averages', function () {
    Passport::actingAs($user = User::factory()->create());
    Review::forceCreate(['user_id' => User::factory()->create()->id, 'listing_id' => 'Rockets', 'rating' => 2]);

    $this->putJson('/api/app/v1/reviews/Rockets', ['rating' => 5])->assertOk();
    $this->putJson('/api/app/v1/reviews/Rockets', ['rating' => 4, 'body' => 'Good.'])->assertOk()->assertJson(['rating' => 4, 'body' => 'Good.']);
    $this->putJson('/api/app/v1/reviews/Rockets', ['rating' => 9])->assertUnprocessable();
    $this->putJson('/api/app/v1/reviews/Nope', ['rating' => 3])->assertNotFound()->assertExactJson(['error' => 'not_found', 'message' => 'No mod with that id.']);

    $this->getJson('/api/app/v1/reviews')->assertExactJson(['Rockets' => ['rating' => 4, 'body' => 'Good.']]);
    $this->getJson('/api/app/v1/ratings')->assertJson(['Rockets' => ['average' => 3, 'count' => 2]]);

    $this->deleteJson('/api/app/v1/reviews/Rockets')->assertNoContent();
    expect($user->reviews()->count())->toBe(0);
});

it('follows and unfollows, and reads and clears the notifications', function () {
    Passport::actingAs($user = User::factory()->create());

    $this->putJson('/api/app/v1/follows/mod/Rockets')->assertNoContent();
    $this->putJson('/api/app/v1/follows/mod/Rockets')->assertNoContent();
    $this->putJson('/api/app/v1/follows/ship/Rockets')->assertNotFound()->assertJson(['error' => 'not_found']);
    $this->getJson('/api/app/v1/follows')->assertExactJson([['kind' => 'mod', 'id' => 'Rockets']]);
    $this->deleteJson('/api/app/v1/follows/mod/Rockets')->assertNoContent();
    $this->getJson('/api/app/v1/follows')->assertExactJson([]);

    $user->notify(new SiteActivity('release', 'Rockets', 'https://ksamods.gg/mods/Rockets', '1.1.0'));
    $this->getJson('/api/app/v1/notifications')
        ->assertJsonPath('0.data.subject.name', 'Rockets')
        ->assertJsonPath('0.read', false);
    $this->postJson('/api/app/v1/notifications/read')->assertNoContent();
    expect($user->unreadNotifications()->count())->toBe(0);
});

it('keeps instances on the account, each player their own', function () {
    $data = ['mods' => [['id' => 'Rockets', 'version' => '1.0.0']], 'profiles' => new stdClass, 'settings' => "[Graphics]\n"];
    Passport::actingAs(User::factory()->create());

    $this->putJson('/api/app/v1/instances/My Career', ['data' => json_encode($data)])->assertOk()->assertJson(['name' => 'My Career']);
    $this->putJson('/api/app/v1/instances/My Career', ['data' => json_encode([...$data, 'settings' => ''])])->assertOk();
    $this->getJson('/api/app/v1/instances')->assertJsonCount(1)->assertJsonPath('0.name', 'My Career');
    // An empty object comes back as one, not as a list.
    $this->getJson('/api/app/v1/instances/My Career')->assertJsonPath('data.settings', '')->assertSee('"profiles":{}', false);
    $this->putJson('/api/app/v1/instances/List', ['data' => '[1, 2]'])->assertUnprocessable();
    $this->putJson('/api/app/v1/instances/Big', ['data' => json_encode(['x' => str_repeat('a', 600 * 1024)])])->assertUnprocessable();

    Passport::actingAs(User::factory()->create());
    $this->getJson('/api/app/v1/instances/My Career')->assertNotFound()->assertJson(['error' => 'not_found']);
    $this->getJson('/api/app/v1/instances')->assertExactJson([]);
});

it('notes crash hints without an account or IP address, and shows them to the mod\'s managers', function () {
    $hint = ['mod' => 'Rockets', 'version' => '1.0.0', 'game_version' => '2026.11.10.5801', 'alongside' => ['Wings@1.0.0']];

    $this->postJson('/api/app/v1/crash-hints', $hint)->assertNoContent();
    $this->postJson('/api/app/v1/crash-hints', [...$hint, 'version' => '0.9.0'])->assertNoContent();
    $this->postJson('/api/app/v1/crash-hints', [...$hint, 'mod' => 'Nope'])->assertNotFound();
    expect(DB::table('crash_hints')->count())->toBe(2)
        ->and(array_keys((array) DB::table('crash_hints')->first()))->toBe(['id', 'listing_id', 'version', 'game_version', 'alongside', 'created_at', 'reporter'])
        // Only a daily hash of the address, the same for one sender on one day.
        ->and(DB::table('crash_hints')->pluck('reporter')->unique()->all())->toHaveCount(1)
        ->and(DB::table('crash_hints')->value('reporter'))->toMatch('/^[0-9a-f]{64}$/')->not->toContain('127.0.0.1');

    // My mods asks GitHub who controls each listing's repository; Rockets names none, so stub it.
    Cache::put('my-mods:'.($user = User::factory()->create())->id, ['Rockets' => 'owner'], 300);
    $this->actingAs($user)->get('/my-mods')->assertInertia(fn (Assert $page) => $page
        ->component('Mods/Mine')
        ->where('mods.0.crashes.total', 2)
        ->where('mods.0.crashes.alongside.0', ['mod' => 'Wings', 'count' => 2]));

    $this->travel(91)->days();
    $this->artisan('schedule:test', ['--name' => 'crash-hints:prune'])->assertSuccessful();
    expect(DB::table('crash_hints')->count())->toBe(0);
});

it('answers a refusal with an error code too, such as publishing a pack without GitHub', function () {
    Passport::actingAs(User::factory()->create(['github_token' => null, 'github_scopes' => null]));

    $this->postJson('/api/app/v1/packs', ['id' => 'my-pack'])->assertForbidden()->assertExactJson([
        'error' => 'forbidden',
        'message' => 'Connect GitHub on ksamods.gg, with access to public repositories, to publish packs.',
    ]);
});

it('shares a kept instance with other players\' apps, without its settings or launch arguments', function () {
    Passport::actingAs($owner = User::factory()->create(['name' => 'SafeShows']));
    $data = ['format' => 1, 'mods' => ['format' => 1, 'mods' => [['id' => 'Rockets', 'version' => '1.0.0']]], 'loader' => ['id' => 'StarMap', 'version' => '0.4.6'],
        'launch_args' => ['--path', 'C:\Users\me'], 'profiles' => ['Light' => ['Rockets' => true]], 'settings' => "[Graphics]\n"];
    $this->putJson('/api/app/v1/instances/My Career', ['data' => json_encode($data)])->assertOk();

    $id = $this->postJson('/api/app/v1/instances/My Career/share')->assertOk()->json('id');
    expect($id)->toHaveLength(24)
        ->and($this->postJson('/api/app/v1/instances/My Career/share')->json('id'))->toBe($id)
        ->and($this->getJson('/api/app/v1/instances')->json('0.shared'))->toBe($id);

    $shared = $this->getJson("/api/app/v1/shared-instances/{$id}")->assertOk()->assertJsonPath('owner', 'SafeShows')->json('data');
    expect(array_keys($shared))->toBe(['format', 'mods', 'loader', 'profiles'])
        ->and($shared['mods']['mods'][0]['id'])->toBe('Rockets');

    $this->deleteJson('/api/app/v1/instances/My Career/share')->assertNoContent();
    $this->getJson("/api/app/v1/shared-instances/{$id}")->assertNotFound()->assertJson(['error' => 'not_found']);
});

it('tells the app where to listen for notifications, and authorizes only the player\'s own channel', function () {
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'app-key', 'broadcasting.connections.reverb.secret' => 'app-secret',
        'broadcasting.connections.reverb.app_id' => '1', 'broadcasting.connections.reverb.options.host' => 'ws.ksamods.gg']);
    // The channel rules go on the broadcaster in use, chosen at start-up as null in tests.
    require base_path('routes/channels.php');
    Passport::actingAs($player = User::factory()->create());

    $this->getJson('/api/app/v1/realtime')->assertOk()->assertJson([
        'key' => 'app-key', 'host' => 'ws.ksamods.gg', 'channel' => "private-App.Models.User.{$player->id}",
        'event' => 'Illuminate\Notifications\Events\BroadcastNotificationCreated',
    ]);
    $this->postJson('/api/app/v1/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => "private-App.Models.User.{$player->id}"])
        ->assertOk()->assertJsonStructure(['auth']);
    $this->postJson('/api/app/v1/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-App.Models.User.'.($player->id + 1)])
        ->assertForbidden();
});
