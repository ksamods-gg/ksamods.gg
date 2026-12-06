<?php

use App\Enums\Role;
use App\Jobs\MirrorShareRelease;
use App\Jobs\ProposeShareListing;
use App\Models\Share;
use App\Models\ShareRelease;
use App\Models\ShareUpload;
use App\Models\User;
use App\Support\ContentIndex;
use App\Support\Share\ArchiveMirror;
use App\Support\Share\Attestation;
use App\Support\Share\Signer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    Storage::fake('public');

    // Passport's own keys, which signed-in API requests need.
    if (! file_exists(storage_path('oauth-private.key'))) {
        Artisan::call('passport:keys');
    }

    // A key of the fake GitHub App, made for these tests only, so its tokens can be checked as
    // GitHub checks them.
    $this->appKey = (string) file_get_contents(__DIR__.'/../fixtures/github-app-test.pem');

    config([
        'share.disk' => 'public',
        'share.public_url' => 'https://files.test/',
        'share.signing_key' => Signer::generate(),
        'share.authored_repository' => 'ksamods-test/content-index',
        'share.fork' => 'ksamods-bot/content-index',
        'share.github_app.id' => '123456',
        'share.github_app.private_key' => $this->appKey,
        'share.fork_token' => 'fork-token',
    ]);
    // The App's token of each installation token request, and the token of each other request by path.
    $this->appTokens = [];
    $this->tokens = [];

    // The pull requests the bot opened, and the files of each push.
    $this->pulls = [];
    $this->trees = [];
    $this->commits = [];
    $this->merged = false;
    $this->closed = [];
    $this->openBranch = null;
    // Whether GitHub refuses the fork's token creating a branch, as for a token without Workflows.
    $this->refsRefused = false;
    // archive.org: what was uploaded and deleted, and how many times a download is not served yet.
    $this->mirrored = [];
    $this->unmirrored = [];
    $this->notServedYet = 0;
    $this->uploads = 0;

    Http::fake(function (HttpRequest $request) {
        $url = $request->url();

        if ($url === ContentIndex::URL) {
            return Http::response(['tags' => [], 'listings' => [
                ['id' => 'PartsPack', 'published_at' => '2026-01-01T00:00:00Z', 'updated_at' => '2026-01-01T00:00:00Z', 'authored' => ['type' => 'mod', 'name' => 'Parts Pack'], 'releases' => []],
                ['id' => 'StarMap', 'published_at' => '2026-01-01T00:00:00Z', 'updated_at' => '2026-01-01T00:00:00Z', 'authored' => ['type' => 'mod-loader', 'name' => 'StarMap'], 'releases' => []],
            ]]);
        }

        if (str_contains($url, 'snapshot-')) {
            return Http::response(status: 404);
        }

        if (str_starts_with($url, 'https://s3.us.archive.org/')) {
            $item = substr($url, strlen('https://s3.us.archive.org/'));
            if ($request->method() === 'DELETE') {
                $this->unmirrored[] = $item;
            } else {
                $this->uploads++;
                $this->mirrored[$item] = ['headers' => $request->headers(), 'size' => (int) $request->header('x-archive-size-hint')[0]];
            }

            return Http::response('', 200);
        }

        if (str_starts_with($url, 'https://archive.org/download/')) {
            $item = substr($url, strlen('https://archive.org/download/'));

            if ($this->notServedYet > 0 || ! isset($this->mirrored[$item])) {
                $this->notServedYet--;

                return Http::response('', 404);
            }

            return Http::response('', 200, ['Content-Length' => $this->mirrored[$item]['size']]);
        }

        $path = parse_url($url, PHP_URL_PATH);

        if (str_starts_with($url, 'https://api.github.com/') && ! str_contains($path, '/access_tokens') && ! str_ends_with($path, '/installation') && $path !== '/app') {
            $this->tokens[] = [$request->method().' '.$path, $request->header('Authorization')[0] ?? null];
        }

        return match (true) {
            $path === '/repos/ksamods-test/content-index/installation' => Http::response(['id' => 777]),
            $path === '/app' => Http::response(['slug' => 'ksamods-test']),
            $path === '/app/installations/777/access_tokens' => (function () use ($request) {
                $this->appTokens[] = substr($request->header('Authorization')[0], 7);

                return Http::response(['token' => 'installation-token'], 201);
            })(),
            str_ends_with($path, '/merge-upstream') => Http::response([], 200),
            $path === '/repos/ksamods-test/content-index/git/ref/heads/main' => Http::response(['object' => ['sha' => 'main-sha']]),
            str_starts_with($path, '/repos/ksamods-bot/content-index/git/ref/heads/') => Http::response(['object' => ['sha' => 'branch-sha']]),
            str_starts_with($path, '/repos/ksamods-bot/content-index/git/commits/') => Http::response(['tree' => ['sha' => 'tree-sha']]),
            $path === '/repos/ksamods-bot/content-index/git/trees' => (function () use ($request) {
                $this->trees[] = $request['tree'];

                return Http::response(['sha' => 'new-tree']);
            })(),
            $path === '/repos/ksamods-bot/content-index/git/commits' => (function () use ($request) {
                $this->commits[] = $request->data();

                return Http::response(['sha' => 'new-commit']);
            })(),
            $path === '/repos/ksamods-bot/content-index/git/refs' => $this->refsRefused
                ? Http::response(['message' => 'Resource not accessible by personal access token'], 403, ['X-Accepted-GitHub-Permissions' => 'contents=write; workflows=write'])
                : Http::response([], 201),
            str_starts_with($path, '/repos/ksamods-bot/content-index/git/refs/heads/') => Http::response([]),
            $path === '/repos/ksamods-test/content-index/pulls' && $request->method() === 'POST' => (function () use ($request) {
                $this->pulls[] = $request->data();
                $this->openBranch = $request['head'];

                return Http::response(['html_url' => 'https://github.com/ksamods-test/content-index/pull/'.count($this->pulls)], 201);
            })(),
            $path === '/repos/ksamods-test/content-index/pulls/1' => (function () use ($request) {
                if ($request->method() === 'PATCH') {
                    $this->closed[] = $request['state'];
                }

                return Http::response(['merged' => $this->merged, 'state' => $this->merged || $this->closed !== [] ? 'closed' : 'open']);
            })(),
            // Open pull requests: by head, the listing's own; otherwise none that add ids.
            $path === '/repos/ksamods-test/content-index/pulls' => Http::response(
                ($request->data()['head'] ?? null) !== null && $request->data()['head'] === $this->openBranch ? [['number' => 1]] : []
            ),
            default => Http::response(['message' => "unexpected {$request->method()} {$url}"], 500),
        };
    });
});

/**
 * A vehicle archive, as an upload.
 */
function vehicleUpload(string $folder = 'Example Rover'): UploadedFile
{
    $file = tempnam(sys_get_temp_dir(), 'share');
    $zip = new ZipArchive;
    $zip->open($file, ZipArchive::OVERWRITE);
    $zip->addFromString("{$folder}/meta.toml", "name = \"{$folder}\"\nversion = \"2026.10.10.5554\"\n");
    $zip->addFromString("{$folder}/vehicle.xml", '<Vehicle/>');
    $zip->close();

    return UploadedFile::fake()->createWithContent('vehicle.zip', (string) file_get_contents($file));
}

const NEEDS_PARTS = "[[dependencies]]\nid = \"PartsPack\"\nkind = \"required\"\nmin = \"1.4.0\"\n";

/**
 * Uploads and publishes a new vehicle through the API, as a signed-in client.
 *
 * @param  array<string, mixed>  $listing
 */
function publishVehicle(User $user, array $listing = [], string $dependencies = NEEDS_PARTS): TestResponse
{
    Passport::actingAs($user);
    $upload = test()->postJson('/api/share/v1/uploads', ['archive' => vehicleUpload(), 'dependencies' => $dependencies])->assertCreated()->json('upload');

    return test()->postJson("/api/share/v1/uploads/{$upload}/publish", [
        'version' => '1.0.0',
        'status' => 'stable',
        'id' => 'ExampleRover',
        'name' => 'Example Rover',
        'authors' => ['Maxi'],
        'abstract' => 'A six-wheel rover for the Moon.',
        'license' => 'CC-BY-4.0',
        ...$listing,
    ]);
}

/**
 * A data file of the share disk, after checking its signature as the index does (rule 22).
 *
 * @return array<string, mixed>
 */
function signedFile(string $path): array
{
    $bytes = Storage::disk('public')->get($path);
    $signature = Storage::disk('public')->get("{$path}.sig");

    expect($bytes)->not->toBeNull()
        ->and(Signer::verify((string) $bytes, (string) $signature, Signer::publicKey()))->toBeTrue()
        ->and(str_starts_with((string) $bytes, "\xEF\xBB\xBF"))->toBeFalse();

    return json_decode((string) $bytes, true);
}

describe('the upload API', function () {
    it('checks an upload and answers with its checks, a proposed version and when it expires', function () {
        Passport::actingAs(User::factory()->create());

        $this->postJson('/api/share/v1/uploads', ['archive' => vehicleUpload(), 'dependencies' => NEEDS_PARTS])
            ->assertCreated()
            ->assertJsonStructure(['upload', 'checks' => [['name', 'passed', 'message']], 'version', 'listing', 'expires'])
            ->assertJsonPath('version', '1.0.0')
            ->assertJsonPath('type', 'vehicle')
            ->assertJson(fn ($json) => $json->where('expires', fn (string $expires) => now()->addDay()->lte($expires))->etc());

        // Kept under uploads/, outside the archives/ prefix that downloads names, until it is published.
        expect(ShareUpload::sole())->passed->toBeTrue()->folder->toBe('Example Rover')->path->toStartWith('uploads/');
    });

    it('publishes a new vehicle in the order of rule 9, and opens its pull request from the bot', function () {
        $user = User::factory()->create(['github_id' => '777']);

        publishVehicle($user)->assertCreated()->assertExactJson([
            'id' => 'ExampleRover',
            'type' => 'vehicle',
            'version' => '1.0.0',
            'pull_request' => 'https://github.com/ksamods-test/content-index/pull/1',
            'page' => route('shares.show', ['types' => 'vehicles', 'id' => 'ExampleRover']),
        ]);

        $share = Share::sole();
        $release = ShareRelease::sole();
        Storage::disk('public')->assertExists('archives/vehicle/ExampleRover/1.0.0/ExampleRover-1.0.0.zip');
        expect(Storage::disk('public')->getVisibility($release->path))->toBe('public');

        // The owner record and the release list, signed.
        expect(signedFile('owners/vehicle/ExampleRover.json'))->toBe([
            'id' => 'ExampleRover', 'type' => 'vehicle', 'account' => $user->fresh()->share_account, 'github_id' => 777,
        ]);
        $releaseList = signedFile('releases/vehicle/ExampleRover.json');
        expect($releaseList['downloads'])->toMatchArray(['total' => 0, 'versions' => ['1.0.0' => 0]]);
        expect(Arr::except($releaseList, 'downloads'))->toBe([
            'id' => 'ExampleRover',
            'type' => 'vehicle',
            'releases' => [[
                'version' => '1.0.0',
                'status' => 'stable',
                'url' => route('shares.download', ['type' => 'vehicle', 'id' => 'ExampleRover', 'version' => '1.0.0']),
                'date' => $release->created_at->utc()->format('Y-m-d\TH:i:s\Z'),
            ]],
        ]);

        // The pull request carries exactly the attested change: vehicles/ExampleRover.toml.
        [$file] = $this->trees[0];
        expect($file['path'])->toBe('vehicles/ExampleRover.toml')
            ->and($file['content'])->toContain('ksamods = "ExampleRover"')
            ->and($file['content'])->toContain('homepage = "'.route('shares.show', ['types' => 'vehicles', 'id' => 'ExampleRover']).'"')
            ->and($file['content'])->toContain("[[dependencies]]\nid = \"PartsPack\"\nkind = \"required\"\nmin = \"1.4.0\"");

        $digest = Attestation::digest(['vehicles/ExampleRover.toml' => $file['content']]);
        expect(signedFile("attestations/{$digest}.json"))
            ->toMatchArray(['host' => 'ksamods', 'accounts' => ['vehicle/ExampleRover' => $share->account]]);

        expect($this->pulls[0])->toMatchArray(['base' => 'main'])
            ->and($this->pulls[0]['head'])->toStartWith('ksamods-bot:share/ExampleRover-')
            ->and($share->pull_request_url)->toBe('https://github.com/ksamods-test/content-index/pull/1');

        // The account id in owner records says nothing about the person.
        expect($share->account)->toMatch('/^u_[A-Za-z0-9]{12}$/');
    });

    it('adds a new version without a pull request, unless the dependencies changed', function () {
        $user = User::factory()->create();
        publishVehicle($user)->assertCreated();

        $upload = $this->postJson('/api/share/v1/uploads', ['archive' => vehicleUpload(), 'dependencies' => NEEDS_PARTS, 'listing' => 'ExampleRover'])
            ->assertCreated()->assertJsonPath('version', '1.1.0')->json('upload');
        $this->postJson("/api/share/v1/uploads/{$upload}/publish", ['version' => '1.1.0', 'status' => 'testing'])
            ->assertCreated()->assertJsonPath('pull_request', null);

        expect(signedFile('releases/vehicle/ExampleRover.json')['releases'])->toHaveCount(2)
            ->and(count($this->pulls))->toBe(1);

        // New dependencies: the listing changes, pushed to its open pull request with a new attestation.
        $upload = $this->postJson('/api/share/v1/uploads', ['archive' => vehicleUpload(), 'dependencies' => '', 'listing' => 'ExampleRover'])->json('upload');
        $this->postJson("/api/share/v1/uploads/{$upload}/publish", ['version' => '1.2.0'])
            ->assertCreated()->assertJsonPath('pull_request', 'https://github.com/ksamods-test/content-index/pull/1');

        expect(count($this->pulls))->toBe(1)->and($this->trees)->toHaveCount(2);
        $digest = Attestation::digest(['vehicles/ExampleRover.toml' => $this->trees[1][0]['content']]);
        Storage::disk('public')->assertExists("attestations/{$digest}.json");
    });

    it('answers each refusal with the error code of rule 16', function () {
        $this->postJson('/api/share/v1/uploads', ['archive' => vehicleUpload()])
            ->assertUnauthorized()->assertJson(['error' => 'unauthorized']);

        $owner = User::factory()->create();
        publishVehicle($owner)->assertCreated();

        $other = User::factory()->create();
        Passport::actingAs($other);

        $this->postJson('/api/share/v1/uploads', ['archive' => UploadedFile::fake()->create('rover.zip', 10)])
            ->assertUnprocessable()->assertJson(['error' => 'invalid_archive'])->assertJsonStructure(['checks']);
        $this->postJson('/api/share/v1/uploads', ['archive' => vehicleUpload(), 'listing' => 'ExampleRover'])
            ->assertForbidden()->assertJson(['error' => 'not_owner']);
        // The folder is taken by ExampleRover.
        $this->postJson('/api/share/v1/uploads', ['archive' => vehicleUpload()])
            ->assertUnprocessable()->assertJson(['error' => 'invalid_archive']);

        $upload = fn () => $this->postJson('/api/share/v1/uploads', ['archive' => vehicleUpload('Other Rover')])->json('upload');
        $publish = fn (string $upload, array $listing) => $this->postJson("/api/share/v1/uploads/{$upload}/publish", [
            'version' => '1.0.0', 'name' => 'Other', 'authors' => ['Val'], 'abstract' => 'Another.', 'license' => 'MIT', ...$listing,
        ]);

        $publish($upload(), ['id' => 'PartsPack'])->assertConflict()->assertJson(['error' => 'id_taken']);
        $publish($upload(), ['id' => 'exampleROVER'])->assertConflict()->assertJson(['error' => 'id_taken']);

        $this->travel(3)->days();
        $expired = $upload();
        $this->travel(3)->days();
        $publish($expired, ['id' => 'OtherRover'])->assertStatus(410)->assertJson(['error' => 'upload_expired']);

        $mine = $this->postJson('/api/share/v1/uploads', ['archive' => vehicleUpload('Example Rover'), 'listing' => 'ExampleRover']);
        $mine->assertForbidden();

        Passport::actingAs($owner);
        $again = $this->postJson('/api/share/v1/uploads', ['archive' => vehicleUpload(), 'listing' => 'ExampleRover'])->json('upload');
        $this->postJson("/api/share/v1/uploads/{$again}/publish", ['version' => '1.0.0'])
            ->assertConflict()->assertJson(['error' => 'version_taken']);
    });

    it('limits how many new ids an account claims a day', function () {
        config(['share.new_listings_per_day' => 1]);
        $user = User::factory()->create();
        publishVehicle($user)->assertCreated();

        $upload = $this->postJson('/api/share/v1/uploads', ['archive' => vehicleUpload('Other Rover')])->json('upload');
        $this->postJson("/api/share/v1/uploads/{$upload}/publish", [
            'version' => '1.0.0', 'id' => 'OtherRover', 'name' => 'Other', 'authors' => ['Val'], 'abstract' => 'Another.', 'license' => 'MIT',
        ])->assertTooManyRequests()->assertJson(['error' => 'rate_limited'])->assertJson(fn ($json) => $json->whereType('retry_after', 'integer')->etc());
    });

    it('refuses a dependency on something other than a mod', function () {
        Passport::actingAs(User::factory()->create());

        $this->postJson('/api/share/v1/uploads', ['archive' => vehicleUpload(), 'dependencies' => "[[dependencies]]\nid = \"StarMap\"\nkind = \"required\""])
            ->assertUnprocessable()->assertJson(['error' => 'invalid_request']);
    });
});

describe('the device sign-in', function () {
    it('takes any client_id as a public client, and starts RFC 8628\'s flow', function () {
        $this->post('/api/share/v1/oauth/device_authorization', ['client_id' => 'borea'])
            ->assertOk()
            ->assertJsonStructure(['device_code', 'user_code', 'verification_uri', 'expires_in']);

        $client = Client::sole();
        expect($client->name)->toBe('device:borea')->and($client->confidential())->toBeFalse();

        // The same name reuses its client.
        $this->post('/api/share/v1/oauth/device_authorization', ['client_id' => 'borea'])->assertOk();
        expect(Client::count())->toBe(1);

        $this->post('/api/share/v1/oauth/device_authorization', ['client_id' => 'not a name'])
            ->assertStatus(400)->assertJson(['error' => 'invalid_client']);
    });

    it('signs a client in after the player approves, and lets it refresh its token by its name', function () {
        $start = $this->post('/api/share/v1/oauth/device_authorization', ['client_id' => 'borea'])->json();
        $grant = ['grant_type' => 'urn:ietf:params:oauth:grant-type:device_code', 'client_id' => 'borea', 'device_code' => $start['device_code']];

        expect($start['interval'])->toBe(5)
            ->and($start['verification_uri_complete'])->toContain($start['user_code']);
        $this->post('/api/share/v1/oauth/token', $grant)->assertStatus(400)->assertJson(['error' => 'authorization_pending']);

        $user = User::factory()->create();
        $this->actingAs($user)->get('/oauth/device/authorize?user_code='.$start['user_code']);
        $this->actingAs($user)->post('/oauth/device/authorize', ['auth_token' => session('authToken')])->assertRedirect();

        $this->travel(6)->seconds();
        $tokens = $this->post('/api/share/v1/oauth/token', $grant)->assertOk()->json();
        expect($tokens)->toHaveKeys(['access_token', 'refresh_token', 'expires_in'])
            ->and($user->fresh()->share_consented_at)->not->toBeNull();

        $this->post('/api/share/v1/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => 'borea', 'refresh_token' => $tokens['refresh_token']])
            ->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);
    });

    it('shows the client\'s name when the player approves it', function () {
        $code = $this->post('/api/share/v1/oauth/device_authorization', ['client_id' => 'borea'])->json('user_code');

        $this->actingAs(User::factory()->create())
            ->get('/oauth/device/authorize?user_code='.$code)
            ->assertInertia(fn (Assert $page) => $page->component('Device/Authorize')->where('client', 'borea'));
    });
});

describe('the website', function () {
    it('asks for consent before the first upload, then checks and publishes like the API', function () {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('shares.upload'), ['archive' => vehicleUpload()])
            ->assertSessionHasErrors('consent');

        $response = $this->actingAs($user)->post(route('shares.upload'), [
            'archive' => vehicleUpload(),
            'consent' => '1',
            'dependencies' => [['id' => 'PartsPack', 'kind' => 'required', 'min' => '1.4.0']],
        ]);
        $upload = ShareUpload::sole();
        $response->assertRedirect(route('shares.review', $upload));
        expect($user->fresh()->share_consented_at)->not->toBeNull()
            ->and($upload->dependencies)->toBe([['id' => 'PartsPack', 'kind' => 'required', 'min' => '1.4.0']]);

        $this->actingAs($user)->get(route('shares.review', $upload))
            ->assertInertia(fn (Assert $page) => $page->component('Shares/Review')->where('version', '1.0.0')->where('defaults.name', 'Example Rover'));

        $this->actingAs($user)->post(route('shares.publish', $upload), [
            'version' => '1.0.0', 'status' => 'stable', 'id' => 'ExampleRover', 'name' => 'Example Rover',
            'authors' => 'Maxi, Jeb', 'abstract' => 'A rover.', 'license' => 'CC-BY-4.0', 'tags' => 'rover',
        ])->assertRedirect(route('shares.show', ['types' => 'vehicles', 'id' => 'ExampleRover']));

        expect(Share::sole()->authors)->toBe(['Maxi', 'Jeb']);

        $this->get(route('shares.index', 'vehicles'))
            ->assertInertia(fn (Assert $page) => $page->component('Shares/Index')->where('shares.data.0.id', 'ExampleRover'));
        $this->get(route('shares.show', ['types' => 'vehicles', 'id' => 'ExampleRover']))
            ->assertInertia(fn (Assert $page) => $page->component('Shares/Show')
                ->where('share.dependencies.0.name', 'Parts Pack')
                ->where('share.releases.0.version', '1.0.0'));
    });

    it('shows a failed check on the upload page', function () {
        $user = User::factory()->create(['share_consented_at' => now()]);

        $this->actingAs($user)->post(route('shares.upload'), ['archive' => UploadedFile::fake()->create('rover.zip', 10)])
            ->assertSessionHasErrors(['archive', 'checks']);
    });
});

it('redirects a release url to its archive, and answers 410 once a moderator takes it down', function () {
    publishVehicle(User::factory()->create())->assertCreated();
    $url = route('shares.download', ['type' => 'vehicle', 'id' => 'ExampleRover', 'version' => '1.0.0']);
    $release = ShareRelease::sole();

    $this->get($url)->assertRedirect('https://files.test/archives/vehicle/ExampleRover/1.0.0/ExampleRover-1.0.0.zip');

    $this->actingAs(User::factory()->create())->post(route('shares.take-down', $release))->assertForbidden();
    $this->actingAs(User::factory()->create(['role' => Role::Moderator]))->post(route('shares.take-down', $release))->assertRedirect();

    $this->get($url)->assertStatus(410);
    Storage::disk('public')->assertMissing($release->path);
    expect(signedFile('releases/vehicle/ExampleRover.json')['releases'])->toBe([]);
});

it('rewrites the owner record when the owner links or unlinks GitHub, or deletes their account', function () {
    $user = User::factory()->create(['github_id' => '777']);
    publishVehicle($user)->assertCreated();
    expect(signedFile('owners/vehicle/ExampleRover.json'))->toHaveKey('github_id', 777);

    $user->forceFill(['github_id' => null])->save();
    expect(signedFile('owners/vehicle/ExampleRover.json'))->not->toHaveKey('github_id');

    $user->forceFill(['github_id' => '888'])->save();
    expect(signedFile('owners/vehicle/ExampleRover.json'))->toHaveKey('github_id', 888);

    $account = $user->share_account;
    $user->delete();
    expect(signedFile('owners/vehicle/ExampleRover.json'))->toBe(['id' => 'ExampleRover', 'type' => 'vehicle', 'account' => $account]);
});

it('prints the hosts.toml table that registers this host, laid out as hosts.toml writes it', function () {
    config(['share.bot_id' => 4242, 'app.url' => 'https://ksamods.gg']);

    expect(Artisan::call('share:host'))->toBe(0)
        ->and(trim(Artisan::output()))->toBe(implode("\n", [
            '[ksamods]',
            'kind = "share"',
            'name = "ksamods.gg"',
            'data = "https://files.test/"',
            'downloads = ["https://ksamods.gg/share/files/", "https://files.test/archives/"]',
            'key = "'.Signer::publicKey().'"',
            'retired_keys = []',
            'bot = 4242',
            'api = "https://ksamods.gg/api/share/v1/"',
            'types = ["vehicle", "save"]',
            'max_bytes = { vehicle = 10485760, save = 104857600 }',
            'new_listings_per_day = 5',
            'policy = "https://ksamods.gg/policy"',
        ]));
});

it('refuses to print a table hosts.toml would reject', function () {
    config(['share.bot_id' => 0, 'app.url' => 'http://localhost']);

    expect(Artisan::call('share:host'))->toBe(1)
        ->and(Artisan::output())->toContain('SHARE_BOT_ID')->toContain('APP_URL must be https');
});

describe('Internet Archive mirrors', function () {
    beforeEach(function () {
        config(['share.mirror.access_key' => 'ia-access', 'share.mirror.secret_key' => 'ia-secret']);
        Sleep::fake();
    });

    it('mirrors a release to archive.org after its pull request, and adds the mirror to its entry', function () {
        Queue::fake();

        publishVehicle(User::factory()->create(), ['name' => 'Ракета Rover'])
            // The pull request does not wait for the mirror.
            ->assertCreated()->assertJsonPath('pull_request', fn ($url) => $url !== null);

        expect(signedFile('releases/vehicle/ExampleRover.json')['releases'][0])->not->toHaveKey('mirrors');
        Queue::assertPushed(MirrorShareRelease::class);
        Queue::pushed(MirrorShareRelease::class)->each(fn (MirrorShareRelease $job) => $job->handle());

        $release = ShareRelease::sole();
        $item = ArchiveMirror::identifier($release).'/ExampleRover-1.0.0.zip';
        $headers = $this->mirrored[$item]['headers'];

        expect($item)->toMatch('#^ksamods-vehicle-examplerover-1_0_0-[0-9a-f]{8}/#')
            ->and($headers['Authorization'][0])->toBe('LOW ia-access:ia-secret')
            ->and($headers['User-Agent'][0])->toStartWith('ksamods.gg/')
            ->and($headers['x-archive-meta-collection'][0])->toBe('opensource_media')
            ->and($headers['x-archive-meta-licenseurl'][0])->toBe('https://creativecommons.org/licenses/by/4.0/')
            ->and($headers['x-archive-meta01-creator'][0])->toBe('Maxi')
            // Anything but plain ASCII goes in archive.org's uri() form.
            ->and($headers['x-archive-meta-title'][0])->toStartWith('uri(')->toContain(rawurlencode('Ракета'));

        expect(signedFile('releases/vehicle/ExampleRover.json')['releases'][0]['mirrors'])
            ->toBe(['https://archive.org/download/'.$item])
            ->and($release->fresh()->listed_at)->not->toBeNull()
            ->and($this->pulls)->toHaveCount(1);
    });

    it('uploads once, and adds the mirror only once archive.org serves it', function () {
        Queue::fake();
        // Not served before the upload, right after it, nor at the next look.
        $this->notServedYet = 3;

        publishVehicle(User::factory()->create())->assertCreated();
        $job = Queue::pushed(MirrorShareRelease::class)->sole();

        $job->handle();
        $job->handle();
        expect(signedFile('releases/vehicle/ExampleRover.json')['releases'][0])->not->toHaveKey('mirrors');

        $job->handle();
        expect(signedFile('releases/vehicle/ExampleRover.json')['releases'][0])->toHaveKey('mirrors')
            ->and($this->uploads)->toBe(1);
    });

    it('deletes the mirror when a release is taken down', function () {
        publishVehicle(User::factory()->create())->assertCreated();
        $release = ShareRelease::sole();

        $this->actingAs(User::factory()->create(['role' => Role::Moderator]))->post(route('shares.take-down', $release));

        expect($this->unmirrored)->toBe([ArchiveMirror::identifier($release).'/ExampleRover-1.0.0.zip']);
    });
});

it('opens pull requests as the GitHub App, and pushes their branches with the fork\'s token', function () {
    publishVehicle(User::factory()->create())->assertCreated();

    // The App's JWT, signed with its key, as GitHub verifies it.
    [$header, $payload, $signature] = explode('.', $this->appTokens[0]);
    $decode = fn (string $part) => base64_decode(strtr($part, '-_', '+/'));
    $public = openssl_pkey_get_details(openssl_pkey_get_private($this->appKey))['key'];
    $claims = json_decode($decode($payload), true);

    expect(json_decode($decode($header), true))->toBe(['alg' => 'RS256', 'typ' => 'JWT'])
        ->and($claims['iss'])->toBe('123456')
        ->and($claims['exp'] - $claims['iat'])->toBeLessThanOrEqual(600)
        ->and(openssl_verify("{$header}.{$payload}", $decode($signature), $public, OPENSSL_ALGO_SHA256))->toBe(1)
        ->and($this->pulls[0]['head'])->toStartWith('ksamods-bot:share/ExampleRover-')
        // Committed as the App's bot user, not as the token's owner.
        ->and($this->commits[0]['author'])->toBe(['name' => 'ksamods-test[bot]', 'email' => config('share.bot_id').'+ksamods-test[bot]@users.noreply.github.com']);

    // The authored repository with the App's installation token, which an org may require; the fork with the fork's token.
    foreach ($this->tokens as [$call, $token]) {
        expect($token)->toBe(str_contains($call, ' /repos/ksamods-test/') ? 'Bearer installation-token' : 'Bearer fork-token', $call);
    }
});

it('names the permissions GitHub wants when it refuses the fork\'s branch', function () {
    Queue::fake();
    $this->refsRefused = true;
    publishVehicle(User::factory()->create());

    // Publishing reports the failure and queues the proposal; the queued run fails the same way.
    Queue::assertPushed(ProposeShareListing::class);
    expect(fn () => ProposeShareListing::run(Share::sole(), true))
        ->toThrow(RuntimeException::class, 'permissions it accepts: contents=write; workflows=write');
});

it('purges a listing that never reached the index, with its files and pull request', function () {
    publishVehicle(User::factory()->create())->assertCreated();
    $share = Share::sole();
    $branch = $share->branch;
    // Its pull request is closed where it was opened, even after the authored repository changed.
    config(['share.authored_repository' => 'KSAModding/content-index']);

    $this->artisan('share:purge', ['type' => 'vehicle', 'id' => 'ExampleRover', '--force' => true])->assertSuccessful();

    expect(Share::count())->toBe(0)->and(ShareRelease::count())->toBe(0)
        ->and($this->closed)->toBe(['closed'])
        ->and(collect($this->tokens)->pluck(0))->toContain("DELETE /repos/ksamods-bot/content-index/git/refs/heads/{$branch}");
    Storage::disk('public')->assertMissing([
        'archives/vehicle/ExampleRover/1.0.0/ExampleRover-1.0.0.zip',
        'releases/vehicle/ExampleRover.json', 'releases/vehicle/ExampleRover.json.sig',
        'owners/vehicle/ExampleRover.json', 'owners/vehicle/ExampleRover.json.sig',
    ]);
});

it('refuses to purge a listing whose pull request was merged', function () {
    publishVehicle(User::factory()->create())->assertCreated();
    $this->merged = true;

    $this->artisan('share:purge', ['type' => 'vehicle', 'id' => 'ExampleRover', '--force' => true])->assertFailed();

    expect(Share::count())->toBe(1)->and($this->closed)->toBe([]);
});

describe('owner notifications', function () {
    beforeEach(fn () => config(['share.github_app.webhook_secret' => 'hook-secret']));

    $webhook = function (array $payload, string $secret = 'hook-secret', string $event = 'pull_request') {
        $body = (string) json_encode($payload);

        return test()->call('POST', '/github/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GITHUB_EVENT' => $event,
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret),
        ], $body);
    };

    it('tells the owner when the listing is merged into the index', function () use ($webhook) {
        $owner = User::factory()->create();
        publishVehicle($owner)->assertCreated();
        $url = Share::sole()->pull_request_url;

        $webhook(['action' => 'closed', 'pull_request' => ['html_url' => $url, 'merged' => true]])->assertOk();

        expect(Share::sole()->pull_request_state)->toBe('merged')
            ->and($owner->notifications()->sole()->data)->toMatchArray(['kind' => 'share_merged', 'url' => Share::sole()->url()]);
    });

    it('tells the owner when the pull request closes without merging, linking to it', function () use ($webhook) {
        $owner = User::factory()->create();
        publishVehicle($owner)->assertCreated();
        $url = Share::sole()->pull_request_url;

        $webhook(['action' => 'closed', 'pull_request' => ['html_url' => $url, 'merged' => false]])->assertOk();

        expect(Share::sole()->pull_request_state)->toBe('closed')
            ->and($owner->notifications()->sole()->data)->toMatchArray(['kind' => 'share_closed', 'url' => $url]);
    });

    it('refuses a webhook call that GitHub did not sign', function () use ($webhook) {
        publishVehicle(User::factory()->create())->assertCreated();

        $webhook(['action' => 'closed', 'pull_request' => ['html_url' => Share::sole()->pull_request_url, 'merged' => true]], 'wrong')->assertUnauthorized();

        expect(Share::sole()->pull_request_state)->toBe('open');
    });

    it('settles a pull request opened before its state was tracked, once in six hours and without telling the owner', function () {
        $owner = User::factory()->create();
        publishVehicle($owner)->assertCreated();
        Share::sole()->forceFill(['pull_request_state' => null])->save();
        $this->merged = true;
        $asked = fn () => Http::recorded(fn ($request) => $request->method() === 'GET' && str_ends_with($request->url(), '/pulls/1'))->count();

        $this->artisan('shares:sync-pull-requests')->assertSuccessful();
        $this->artisan('shares:sync-pull-requests')->assertSuccessful();

        expect(Share::sole()->pull_request_state)->toBe('merged')
            ->and($asked())->toBe(1)
            ->and($owner->notifications()->count())->toBe(0);
    });

    it('catches a merge the webhook missed, and tells the owner as the webhook would', function () {
        $owner = User::factory()->create();
        publishVehicle($owner)->assertCreated();
        $this->merged = true;

        $this->artisan('shares:sync-pull-requests')->assertSuccessful();

        expect(Share::sole()->pull_request_state)->toBe('merged')
            ->and($owner->notifications()->sole()->data)->toMatchArray(['kind' => 'share_merged']);
    });

    it('tells the owner when a moderator takes a release down', function () {
        $owner = User::factory()->create();
        publishVehicle($owner)->assertCreated();

        $this->actingAs(User::factory()->create(['role' => Role::Moderator]))->post(route('shares.take-down', ShareRelease::sole()));

        expect($owner->notifications()->sole()->data)->toMatchArray(['kind' => 'share_taken_down', 'version' => '1.0.0']);
    });
});

describe('owner tools', function () {
    it('lets the owner edit the listing text, and pushes it to the listing pull request', function () {
        $owner = User::factory()->create();
        publishVehicle($owner)->assertCreated();

        $this->actingAs($owner)->put('/vehicles/ExampleRover', [
            'name' => 'Example Rover Mk2', 'abstract' => 'A sturdier rover.', 'description' => 'Six wheels.',
            'license' => 'CC-BY-SA-4.0', 'tags' => 'rover, six-wheels',
        ])->assertRedirect('/vehicles/ExampleRover');

        $share = Share::sole();
        expect($share->name)->toBe('Example Rover Mk2')->and($share->tags)->toBe(['rover', 'six-wheels'])
            // Into the open pull request, not a second one.
            ->and($this->pulls)->toHaveCount(1)
            ->and(collect(end($this->trees))->firstWhere('path', 'vehicles/ExampleRover.toml')['content'])->toContain('Example Rover Mk2');
    });

    it('refuses edits from anyone but the owner, and bad listing text', function () {
        $owner = User::factory()->create();
        publishVehicle($owner)->assertCreated();

        $this->actingAs(User::factory()->create())->get('/vehicles/ExampleRover/edit')->assertForbidden();
        $this->actingAs($owner)->put('/vehicles/ExampleRover', ['name' => 'X', 'abstract' => 'Y', 'license' => 'not a license!'])
            ->assertSessionHasErrors('listing');
    });

    it('lets the owner take down their own release', function () {
        $owner = User::factory()->create();
        publishVehicle($owner)->assertCreated();

        $this->actingAs($owner)->post(route('shares.take-down', ShareRelease::sole()))->assertRedirect();
        $this->actingAs(User::factory()->create())->post(route('shares.take-down', ShareRelease::sole()))->assertForbidden();

        expect(ShareRelease::sole()->taken_down_at)->not->toBeNull()
            // Nobody to tell: the owner did it.
            ->and($owner->notifications()->count())->toBe(0);
    });

    it('lets the owner delete a listing that never reached the index, and not one that did', function () {
        $owner = User::factory()->create();
        publishVehicle($owner)->assertCreated();
        Share::sole()->forceFill(['pull_request_state' => 'merged'])->save();

        $this->actingAs($owner)->delete('/vehicles/ExampleRover')->assertSessionHasErrors('listing');
        expect(Share::count())->toBe(1);

        Share::sole()->forceFill(['pull_request_state' => 'open'])->save();
        $this->actingAs($owner)->delete('/vehicles/ExampleRover')->assertRedirect('/vehicles');

        expect(Share::count())->toBe(0)->and($this->closed)->toBe(['closed']);
    });
});

describe('the admin share panel', function () {
    it('is for admins only', function () {
        $this->actingAs(User::factory()->create(['role' => Role::Moderator]))->get('/admin/shares')->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => Role::Admin]))->get('/admin/shares')->assertOk();
    });

    it('shows the listings and fixes them: propose again, mirror again, delete', function () {
        Queue::fake([MirrorShareRelease::class]);
        publishVehicle(User::factory()->create())->assertCreated();
        $admin = User::factory()->create(['role' => Role::Admin]);
        $share = Share::sole();

        $this->actingAs($admin)->get('/admin/shares')->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Shares')
            ->where('listings.data.0.listing_id', 'ExampleRover')
            ->where('listings.data.0.pull_request_state', 'open'));

        $this->actingAs($admin)->post("/admin/shares/{$share->id}/propose")->assertSessionHasNoErrors();
        // Pushed to the open pull request.
        expect($this->pulls)->toHaveCount(1)->and($this->trees)->toHaveCount(2);

        $this->actingAs($admin)->post('/admin/shares/releases/'.ShareRelease::sole()->id.'/mirror');
        Queue::assertPushed(MirrorShareRelease::class);

        $this->actingAs($admin)->delete("/admin/shares/{$share->id}")->assertSessionHasNoErrors();
        expect(Share::count())->toBe(0);
    });
});

// A PNG of the given size, as an upload.
function screenshotUpload(int $width = 3000, int $height = 1000): UploadedFile
{
    $image = imagecreatetruecolor($width, $height);
    imagefilledrectangle($image, 0, 0, $width, $height, imagecolorallocate($image, 21, 115, 109));
    ob_start();
    imagepng($image);

    return UploadedFile::fake()->createWithContent('shot.png', (string) ob_get_clean());
}

describe('screenshots', function () {
    it('takes the owner\'s screenshots as WebP, cuts the icon from the cover, and proposes them', function () {
        $owner = User::factory()->create();
        publishVehicle($owner)->assertCreated();

        $this->actingAs($owner)->post('/vehicles/ExampleRover/images', ['images' => [screenshotUpload(), screenshotUpload(800, 600)]])
            ->assertSessionHasNoErrors();

        $share = Share::sole();
        [$first, $second] = $share->images()->get();
        expect([$first->width, $first->height, $first->position, $second->position])->toBe([1920, 640, 0, 1])
            ->and(substr((string) Storage::disk('public')->get($first->path), 8, 4))->toBe('WEBP')
            ->and($share->icon)->toMatchArray(['width' => 512, 'height' => 512]);

        // The listing document names both, and its description shows them.
        $document = collect(end($this->trees))->firstWhere('path', 'vehicles/ExampleRover.toml')['content'];
        expect($document)->toContain("ksa-image:screenshot-{$first->id}")
            ->toContain('[images.icon]')
            ->toContain('[[images.description]]')
            ->toContain($first->sha256);
    });

    it('makes another screenshot the cover, and lets a moderator remove one', function () {
        $owner = User::factory()->create();
        publishVehicle($owner)->assertCreated();
        $this->actingAs($owner)->post('/vehicles/ExampleRover/images', ['images' => [screenshotUpload(), screenshotUpload(800, 600)]]);
        [$first, $second] = Share::sole()->images()->get();

        $this->actingAs($owner)->post(route('shares.images.cover', $second))->assertRedirect();
        expect(Share::sole()->images()->first()->is($second))->toBeTrue();

        $this->actingAs(User::factory()->create())->delete(route('shares.images.destroy', $first))->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => Role::Moderator]))->delete(route('shares.images.destroy', $first))->assertRedirect();

        expect(Share::sole()->images()->pluck('id')->all())->toBe([$second->id]);
        Storage::disk('public')->assertMissing($first->path);
    });

    it('takes screenshots from a client, up to six, and refuses what is not an image', function () {
        $owner = User::factory()->create();
        publishVehicle($owner)->assertCreated();
        Passport::actingAs($owner);

        foreach (range(1, 6) as $n) {
            $this->postJson('/api/share/v1/listings/vehicle/ExampleRover/images', ['image' => screenshotUpload(400, 300)])->assertCreated();
        }

        $this->postJson('/api/share/v1/listings/vehicle/ExampleRover/images', ['image' => screenshotUpload(400, 300)])
            ->assertStatus(422)->assertJsonPath('error', 'invalid_request');
        $this->getJson('/api/share/v1/listings/vehicle/ExampleRover/images')->assertOk()->assertJsonCount(6, 'images')->assertJsonPath('images.0.cover', true);

        $id = Share::sole()->images()->first()->id;
        $this->deleteJson("/api/share/v1/listings/vehicle/ExampleRover/images/{$id}")->assertNoContent();
        $this->postJson('/api/share/v1/listings/vehicle/ExampleRover/images', ['image' => UploadedFile::fake()->createWithContent('a.png', 'not an image')])
            ->assertStatus(422);

        Passport::actingAs(User::factory()->create());
        $this->postJson('/api/share/v1/listings/vehicle/ExampleRover/images', ['image' => screenshotUpload()])->assertForbidden();
    });
});

describe('the owner\'s listing over the API', function () {
    it('changes the listing text, keeping the fields left out', function () {
        $owner = User::factory()->create();
        publishVehicle($owner)->assertCreated();
        Passport::actingAs($owner);

        $this->patchJson('/api/share/v1/listings/vehicle/ExampleRover', ['abstract' => 'A sturdier rover.'])
            ->assertOk()
            ->assertJsonPath('page', route('shares.show', ['types' => 'vehicles', 'id' => 'ExampleRover']));

        expect(Share::sole())->abstract->toBe('A sturdier rover.')->name->toBe('Example Rover');
        $this->patchJson('/api/share/v1/listings/vehicle/ExampleRover', ['license' => 'not a license!'])
            ->assertStatus(422)->assertJsonPath('error', 'invalid_request');

        Passport::actingAs(User::factory()->create());
        $this->patchJson('/api/share/v1/listings/vehicle/ExampleRover', ['name' => 'Mine now'])->assertForbidden();
    });

    it('takes a version down for its owner', function () {
        $owner = User::factory()->create();
        publishVehicle($owner)->assertCreated();
        Passport::actingAs($owner);

        $this->postJson('/api/share/v1/listings/vehicle/ExampleRover/releases/9.9.9/take-down')->assertNotFound();
        $this->postJson('/api/share/v1/listings/vehicle/ExampleRover/releases/1.0.0/take-down')
            ->assertOk()->assertJson(['version' => '1.0.0', 'taken_down' => true]);

        expect(ShareRelease::sole()->taken_down_at)->not->toBeNull();
        $this->get('/share/files/vehicle/ExampleRover/1.0.0')->assertStatus(410);
    });
});

it('serves a release download without a session, so a CDN can cache it', function () {
    publishVehicle(User::factory()->create())->assertCreated();

    $response = $this->get('/share/files/vehicle/ExampleRover/1.0.0')->assertRedirect();

    expect($response->headers->getCookies())->toBe([])
        ->and($response->headers->get('Cache-Control'))->toContain('max-age=600')->toContain('public');
});
