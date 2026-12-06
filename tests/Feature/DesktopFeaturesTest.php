<?php

use App\Models\SyncedInstance;
use App\Models\User;
use App\Support\ContentIndex;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    Http::fake([
        ContentIndex::URL => Http::response(['tags' => ['mod' => []], 'listings' => array_map(fn (string $id) => [
            'id' => $id, 'published_at' => '2026-01-01T00:00:00Z', 'updated_at' => '2026-01-01T00:00:00Z',
            'authored' => ['type' => 'mod', 'name' => "{$id} Mod"],
            'releases' => [['version' => '1.1.0', 'release_status' => 'stable', 'release_date' => '2026-01-01T00:00:00Z', 'download' => ['url' => 'https://example.com/x.zip']]],
        ], ['Rockets', 'Wings'])]),
        'api.github.com/repos/ksamods-gg/ksamods-desktop/releases/latest' => Http::response([
            'tag_name' => 'v1.1.2', 'published_at' => '2026-12-06T14:26:53Z', 'html_url' => 'https://github.com/ksamods-gg/ksamods-desktop/releases/tag/v1.1.2',
            'assets' => [
                ['name' => 'ksamods-desktop_1.1.2_x64-setup.exe', 'browser_download_url' => 'https://example.com/setup.exe', 'size' => 9000000],
                ['name' => 'ksamods-desktop_1.1.2_amd64.deb', 'browser_download_url' => 'https://example.com/app.deb', 'size' => 8000000],
                ['name' => 'ksamods_1.1.2_aarch64.dmg', 'browser_download_url' => 'https://example.com/app.dmg', 'size' => 7000000],
                ['name' => 'latest.json', 'browser_download_url' => 'https://example.com/latest.json', 'size' => 100],
            ],
        ]),
    ]);
});

// An instance as the app keeps it: format 1, its mod list nested, the loader with its version.
function keptInstance(User $user, array $extra = []): SyncedInstance
{
    return SyncedInstance::create(['user_id' => $user->id, 'name' => 'My Career', 'data' => json_encode([
        'format' => 1,
        'mods' => ['format' => 1, 'mods' => [['id' => 'Rockets', 'version' => '1.0.0'], ['id' => 'Wings', 'version' => '1.1.0', 'enabled' => false], ['id' => 'Unlisted', 'version' => '0.1.0']]],
        'loader' => ['id' => 'StarMap', 'version' => '0.4.6'],
        'launch_args' => ['--data', 'C:\\Users\\me\\KSA'],
        'settings' => "[Graphics]\nquality = 2\n",
        ...$extra,
    ])]);
}

it('reads the instances as the app keeps them', function () {
    keptInstance($user = User::factory()->create());

    $this->actingAs($user)->get(route('settings.instances'))->assertInertia(fn (Assert $page) => $page
        ->where('instances.0.mods', 3)
        ->where('instances.0.enabled', 2)
        ->where('instances.0.loader', 'StarMap')
        ->where('instances.0.shared_url', null));
});

it('shares an instance at a public page without its settings or launch arguments, and stops sharing', function () {
    $instance = keptInstance($user = User::factory()->create(['name' => 'SafeShows']));

    $this->actingAs($user)->post(route('settings.instances.share', $instance))->assertRedirect();
    $slug = $instance->fresh()->share_slug;
    expect($slug)->toHaveLength(24);

    auth()->logout();
    $response = $this->get(route('instances.show', $slug))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Instances/Show')
        ->where('instance.owner', 'SafeShows')
        ->where('instance.loader', 'StarMap')
        ->where('instance.mods', fn ($mods) => collect($mods)->pluck('id')->all() === ['Rockets', 'Unlisted', 'Wings'])
        ->where('instance.mods.0.newer', '1.1.0')
        ->where('instance.mods.1.listed', false)
        ->where('owns', false));
    expect($response->getContent())->not->toContain('quality')->not->toContain('KSA')
        ->and($response->headers->get('X-Robots-Tag'))->toContain('noindex');

    $this->actingAs($user)->delete(route('settings.instances.unshare', $instance))->assertRedirect();
    $this->get(route('instances.show', $slug))->assertNotFound();
});

it('starts a pack from the player\'s own shared instance, with its mods that are on', function () {
    $instance = keptInstance($user = User::factory()->create(['github_token' => 'gho_x', 'github_scopes' => 'public_repo']));
    $instance->forceFill(['share_slug' => str_repeat('a', 24)])->save();

    $this->actingAs($user)->get(route('packs.create', ['instance' => $instance->share_slug]))->assertInertia(fn (Assert $page) => $page
        ->where('start', [['id' => 'Rockets', 'version' => '1.0.0'], ['id' => 'Unlisted', 'version' => '0.1.0']]));

    $this->actingAs(User::factory()->create())->get(route('packs.create', ['instance' => $instance->share_slug]))
        ->assertInertia(fn (Assert $page) => $page->where('start', []));
});

it('shows a mod\'s reported problems only once three different people sent them', function () {
    $hint = fn (string $reporter) => DB::table('crash_hints')->insert([
        'listing_id' => 'Rockets', 'version' => '1.0.0', 'game_version' => '2026.11.10.5801',
        'alongside' => json_encode(['Wings@1.1.0']), 'reporter' => $reporter, 'created_at' => now(),
    ]);

    foreach (range(1, 6) as $n) {
        $hint('one-person');
    }
    $this->get(route('mods.show', 'Rockets'))->assertInertia(fn (Assert $page) => $page->where('problems', null));

    $hint('second');
    $hint('third');
    $this->get(route('mods.show', 'Rockets'))->assertInertia(fn (Assert $page) => $page
        ->where('problems.total', 8)
        ->where('problems.versions.0', ['version' => '1.0.0', 'count' => 8])
        ->where('problems.alongside.0', ['id' => 'Wings', 'name' => 'Wings Mod', 'count' => 8])
        ->where('problems.games', ['2026.11.10.5801']));
});

it('shows the desktop app\'s newest downloads by system, or links to GitHub when it cannot ask', function () {
    $this->get(route('desktop-app'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('DesktopApp')
        ->where('release.version', '1.1.2')
        ->where('release.downloads', fn ($downloads) => collect($downloads)->pluck('system')->all() === ['windows', 'linux', 'macos']));

    cache()->flush();
    // A fake answers in the order it was given, so the failing GitHub needs a fresh set of them.
    Http::swap(new Factory);
    Http::fake([ContentIndex::URL => Http::response(['tags' => [], 'listings' => []]), 'api.github.com/*' => Http::response(status: 500)]);
    $this->get(route('desktop-app'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('release', null));
});

it('gives the app a shared instance with its empty objects kept as objects', function () {
    $instance = SyncedInstance::create(['user_id' => User::factory()->create()->id, 'name' => 'Bare', 'share_slug' => str_repeat('b', 24),
        'data' => '{"format":1,"mods":{"format":1,"mods":[]},"profiles":{},"settings":"x"}']);

    $body = $this->get('/api/app/v1/shared-instances/'.$instance->share_slug)->assertOk()->getContent();

    expect($body)->toContain('"profiles":{}')->not->toContain('settings');
});
