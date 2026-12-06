<?php

use App\Enums\Role;
use App\Mail\ReleaseDigest;
use App\Models\Follow;
use App\Models\SeenRelease;
use App\Models\Share;
use App\Models\ShareUpload;
use App\Models\User;
use App\Support\ContentIndex;
use App\Support\Share\DataFiles;
use App\Support\Share\ShareBot;
use App\Support\Share\ShareHost;
use App\Support\Share\Signer;
use App\Support\Toml;
use Illuminate\Foundation\Inspiring;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('ksamods:admin {account : A GitHub login, Discord username or user id} {--moderator : Make them a moderator instead} {--revoke : Remove their role}', function (string $account) {
    $user = User::where('github_login', $account)
        ->orWhere('discord_username', $account)
        ->orWhere('id', ctype_digit($account) ? (int) $account : 0)
        ->first();

    if ($user === null) {
        $this->error("No user is linked to {$account}.");

        return 1;
    }

    $role = match (true) {
        (bool) $this->option('revoke') => null,
        (bool) $this->option('moderator') => Role::Moderator,
        default => Role::Admin,
    };
    $user->forceFill(['role' => $role])->save();
    $this->info($role ? "Made {$user->name} (user {$user->id}) {$role->value}." : "Removed the role of {$user->name} (user {$user->id}).");

    return 0;
})->purpose('Make a user an admin or moderator, who can open the admin panel');

/*
 * The share host (RFC 0094, RFC 0104). Discarding expired uploads (rule 15) and spent sign-ins.
 */
Schedule::command('model:prune', ['--model' => [ShareUpload::class]])->hourly();
Schedule::command('passport:purge')->daily();

/*
 * Download counts go into each release list, which the index reads every six hours; every six
 * hours the lists whose total changed are signed again. The site shows each count live.
 */
Schedule::command('shares:publish-downloads')->cron('10 */6 * * *');

Artisan::command('shares:publish-downloads {--all : Sign every release list again, even those whose total did not change}', function () {
    $count = DataFiles::publishDownloads((bool) $this->option('all'));

    $this->info("Published the download counts of {$count} listings.");
})->purpose('Write the download counts into the release lists whose total changed'); // Also a button in the admin share panel.

/*
 * The webhook tells the site when a listing's pull request closes. This catches what it did not
 * see: pull requests opened before the state was tracked, and a missed webhook. Gently: at most
 * 20 a run, each at most once in six hours, and it stops at GitHub's first error.
 */
Schedule::command('shares:sync-pull-requests')->hourly()->withoutOverlapping();

Artisan::command('shares:sync-pull-requests', function () {
    $checked = 0;
    $changed = 0;

    foreach (Share::whereNotNull('pull_request_url')->where(fn ($query) => $query->whereNull('pull_request_state')->orWhere('pull_request_state', 'open'))->oldest('id')->cursor() as $share) {
        if ($checked >= 20) {
            break;
        }

        if (! Cache::add("share:pull-request-checked:{$share->id}", true, now()->addHours(6))) {
            continue;
        }

        $checked++;

        try {
            $state = ShareBot::pullState($share);
        } catch (Throwable $error) {
            report($error);
            $this->error("GitHub could not be asked about {$share->listing_id}; trying again next run.");

            break;
        }

        if ($state === $share->pull_request_state) {
            continue;
        }

        $was = $share->pull_request_state;
        $share->forceFill(['pull_request_state' => $state])->save();
        $changed++;

        // As the webhook would have; a listing whose state was never known merged long ago, so its owner hears nothing.
        if ($was === 'open') {
            $state === 'merged' ? $share->notifyOwner('share_merged') : $share->notifyOwner('share_closed', url: $share->pull_request_url);
        }
    }

    $this->info("Checked {$checked} pull requests; {$changed} changed.");
})->purpose('Ask GitHub for the state of listing pull requests the webhook has not settled');

/*
 * Following: a new release of a followed mod shows up in its followers' bell, and an email digest
 * gathers those for the players who asked for one.
 */
Schedule::command('follows:check')->everyTenMinutes()->withoutOverlapping();
Schedule::command('digests:send')->hourly()->withoutOverlapping();

/*
 * Download history: the index publishes only each listing's total, so the site notes it daily.
 */
Schedule::command('stats:record')->dailyAt('03:00');

/*
 * The desktop app's crash hints are kept 90 days.
 */
Schedule::call(fn () => DB::table('crash_hints')->where('created_at', '<', now()->subDays(90))->delete())
    ->daily()->name('crash-hints:prune');

Artisan::command('stats:record', function () {
    $today = now()->toDateString();
    $rows = collect(ContentIndex::refresh()['listings'])->map(fn (array $listing) => [
        'listing_id' => $listing['id'],
        'date' => $today,
        'downloads' => (int) ($listing['downloads']['total'] ?? 0),
    ]);

    foreach ($rows->chunk(500) as $chunk) {
        DB::table('download_stats')->upsert($chunk->all(), ['listing_id', 'date'], ['downloads']);
    }

    $this->info("Noted the downloads of {$rows->count()} listings for {$today}.");
})->purpose('Note every listing\'s total downloads for today, for the download charts');

Artisan::command('mail:test {to : The address to send the test email to}', function (string $to) {
    $mailer = (string) config('mail.default');
    $smtp = config('mail.mailers.smtp');
    $this->line("Mailer: {$mailer}".($mailer === 'smtp' ? " ({$smtp['scheme']}://{$smtp['host']}:{$smtp['port']} as {$smtp['username']})" : ''));
    $this->line('From: '.config('mail.from.address').' ('.config('mail.from.name').')');

    try {
        Mail::to($to)->send((new Mailable)->subject('ksamods.gg test email')->markdown('mail.test'));
    } catch (Throwable $error) {
        $this->error('Sending failed: '.$error->getMessage());

        return 1;
    }

    $this->info($mailer === 'log' ? 'Written to the log, not sent: MAIL_MAILER is log.' : "Sent to {$to}. Check its inbox, and its spam folder.");

    return 0;
})->purpose('Send a test email, to check the mail settings');

Artisan::command('follows:check', function () {
    $listings = collect(ContentIndex::snapshot()['listings'])->keyBy('id');

    foreach (Follow::where('kind', 'mod')->distinct()->pluck('listing_id') as $id) {
        $listing = $listings[$id] ?? null;
        $version = $listing === null ? null : SeenRelease::newestVersion($listing);

        if ($version === null) {
            continue;
        }

        $seen = SeenRelease::where('listing_id', $id)->first();

        // The first look at a mod only notes where it stands.
        if ($seen !== null && $seen->version !== $version) {
            Follow::announce('mod', $id, $listing['authored']['name'], $version, route('mods.show', $id), $listing['authored']['images']['icon']['url'] ?? null);
            $this->line("{$id} {$version}");
        }

        SeenRelease::updateOrCreate(['listing_id' => $id], ['version' => $version]);
    }
})->purpose('Tell the followers of each mod about its new release');

Artisan::command('digests:send', function () {
    $periods = ['daily' => now()->subDay(), 'weekly' => now()->subWeek(), 'monthly' => now()->subMonth()];

    $users = User::whereIn('digest_frequency', array_keys($periods))
        ->whereNotNull('digest_email')
        ->whereNotNull('digest_email_verified_at')
        ->get();

    foreach ($users as $user) {
        $since = $periods[$user->digest_frequency] ?? null;

        // An hour's leeway, so a digest sent a little late does not skip the next one.
        if ($since === null || ($user->digest_sent_at !== null && $user->digest_sent_at->isAfter($since->copy()->addHour()))) {
            continue;
        }

        $releases = [];

        foreach ($user->notifications()->where('created_at', '>', $user->digest_sent_at ?? $since)->oldest()->get() as $notification) {
            $data = $notification->data;

            if (($data['kind'] ?? null) === 'release') {
                $releases[] = ['name' => (string) $data['subject']['name'], 'version' => (string) $data['version'], 'url' => (string) $data['url']];
            }
        }

        if ($releases !== []) {
            Mail::to((string) $user->digest_email)->locale($user->locale ?? 'en')->send(new ReleaseDigest($user, $releases));
            $this->line("{$user->id}: ".count($releases));
        }

        $user->forceFill(['digest_sent_at' => now()])->save();
    }
})->purpose('Email each player who asked for one the digest of new releases they follow');

Artisan::command('share:key', function () {
    $this->line('SHARE_SIGNING_KEY='.Signer::generate());
    $this->newLine();
    $this->comment('Keep this secret, in the app and queue environment only. After setting it, run share:host for the public key.');
})->purpose('Make an Ed25519 signing key for the share host\'s data files');

/*
 * The table of a host without GitHub storage (RFC 0104), in the key order and layout of the
 * example in content-index's hosts.toml, checked against what hosts.schema.json accepts.
 */
Artisan::command('share:host', function () {
    $base = rtrim((string) config('app.url'), '/');
    $data = (string) config('share.public_url');
    $bot = (int) config('share.bot_id');
    $problems = array_filter([
        str_starts_with($base, 'https://') ? null : "APP_URL must be https, not {$base}.",
        str_starts_with($data, 'https://') ? null : "SHARE_PUBLIC_URL must be the bucket's https address, not {$data}.",
        $bot >= 1 ? null : 'SHARE_BOT_ID must be the numeric id of the bot GitHub account.',
    ]);

    try {
        $key = Signer::publicKey();
    } catch (RuntimeException $error) {
        $problems[] = $error->getMessage();
    }

    if ($problems !== []) {
        foreach ($problems as $problem) {
            $this->error($problem);
        }

        return 1;
    }

    $string = fn (string $value) => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $list = fn (array $values) => '['.implode(', ', array_map($string, $values)).']';
    $limits = config('share.max_bytes');
    $sizes = is_array($limits) ? implode(', ', array_map(fn ($type, $bytes) => "{$type} = {$bytes}", array_keys($limits), $limits)) : '';

    $this->line(implode("\n", [
        '['.config('share.key').']',
        'kind = "share"',
        'name = '.$string((string) parse_url($base, PHP_URL_HOST)),
        'data = '.$string($data),
        'downloads = '.$list([$base.'/share/files/', $data.'archives/']),
        'key = '.$string($key),
        'retired_keys = '.$list(config('share.retired_keys')),
        "bot = {$bot}",
        'api = '.$string($base.'/api/share/v1/'),
        'types = '.$list(config('share.types')),
        "max_bytes = { {$sizes} }",
        'new_listings_per_day = '.(int) config('share.new_listings_per_day'),
        'policy = '.$string($base.route('policy', absolute: false)),
    ]));

    return 0;
})->purpose('Print the hosts.toml table that registers this share host');

Artisan::command('share:resign', function () {
    $shares = Share::with('releases', 'user')->get();

    foreach ($shares as $share) {
        DataFiles::writeReleaseList($share);
        DataFiles::writeOwnerRecord($share);
    }

    // Attestations are written once, so their signatures are renewed from the stored bytes.
    foreach (DataFiles::disk()->files('attestations') as $path) {
        if (str_ends_with($path, '.json')) {
            DataFiles::disk()->put("{$path}.sig", Signer::sign((string) DataFiles::read($path))."\n", ['visibility' => 'public']);
        }
    }

    $this->info("Signed again: {$shares->count()} listings and their attestations.");
})->purpose('Sign every data file again with the current key, after a key rotation (rule 24)');

Artisan::command('share:purge {type : vehicle or save} {id : The listing id} {--force : Do not ask}', function (string $type, string $id) {
    $share = Share::where('type', $type)->where('listing_id', $id)->first();

    if ($share === null) {
        $this->error("There is no {$type} {$id}.");

        return 1;
    }

    // Only a listing that never reached the index: once it did, a release can only be taken down (rule 18).
    if (ShareHost::listed($share)) {
        $this->error("The {$type} {$id} is in the index, or its pull request was merged. Take its releases down instead.");

        return 1;
    }

    if (! $this->option('force') && ! $this->confirm("Delete the {$type} {$id}, its {$share->releases()->count()} releases, data files and pull request for good?")) {
        return 1;
    }

    ShareHost::purge($share);
    $this->info("Deleted the {$type} {$id}. Its id is free again.");

    return 0;
})->purpose('Delete a shared vehicle or save that never reached the index, with everything it left');
