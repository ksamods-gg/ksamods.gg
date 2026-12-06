<?php

namespace App\Http\Controllers;

use App\Models\Review;
use App\Models\Share;
use App\Support\ContentIndex;
use App\Support\ListingOwnership;
use App\Support\ModSearch;
use App\Support\ModSocial;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * @phpstan-import-type Listing from ContentIndex
 * @phpstan-import-type Release from ContentIndex
 * @phpstan-import-type Snapshot from ContentIndex
 */
class ModController extends Controller
{
    /**
     * The landing page: what ships, what people install and rate, the newest vehicles and saves,
     * and how to install, publish or share.
     */
    public function home(): Response
    {
        $snapshot = ContentIndex::snapshot();
        $listings = collect($snapshot['listings']);
        $ratings = ModSocial::ratings();
        $summaries = $listings->map(fn (array $listing) => [...$this->summary($listing), 'rating' => $ratings[$listing['id']] ?? null]);

        // Stable releases only: nightly builds would crowd out everything else.
        $releases = $listings
            ->flatMap(fn (array $listing) => collect($listing['releases'] ?? [])
                ->where('release_status', 'stable')
                ->map(fn (array $release) => [
                    'mod' => [
                        'id' => $listing['id'],
                        'name' => $listing['authored']['name'],
                        'icon' => $listing['authored']['images']['icon']['url'] ?? null,
                    ],
                    'version' => $release['version'],
                    'date' => $release['release_date'],
                    'ago' => Carbon::parse($release['release_date'])->diffForHumans(),
                    // The log groups releases by day.
                    'day' => $this->dayLabel(Carbon::parse($release['release_date'])),
                    'summary' => $this->firstLine($release['changelog_text'] ?? null),
                    'download_url' => $release['download']['url'],
                ]))
            ->sortByDesc('date')
            ->take(6)
            ->values();
        $popular = $summaries->sortByDesc('downloads')->take(6)->values();
        // Vehicles and saves with a release still up, as their lists show them.
        $shares = Share::whereHas('releases', fn ($query) => $query->whereNull('taken_down_at'));

        return Inertia::render('Home', [
            'releases' => $releases,
            'popular' => $popular,
            // Rated by enough people to mean something, and not a repeat of the shelf above.
            'topRated' => $summaries
                ->filter(fn (array $mod) => ($mod['rating']['count'] ?? 0) >= 3)
                ->whereNotIn('id', $popular->pluck('id'))
                ->sortBy([['rating.average', 'desc'], ['rating.count', 'desc']])
                ->take(3)
                ->values(),
            'shares' => (clone $shares)
                ->with(['releases' => fn ($query) => $query->whereNull('taken_down_at')])
                ->latest('updated_at')
                ->take(4)
                ->get()
                ->map(fn (Share $share) => app(ShareController::class)->summary($share)),
            'counts' => [
                'mods' => $listings->count(),
                'downloads' => $listings->sum(fn (array $listing) => $listing['downloads']['total'] ?? 0),
                'vehicles' => (clone $shares)->where('type', 'vehicle')->count(),
                'saves' => (clone $shares)->where('type', 'save')->count(),
            ],
            'community' => ModSocial::recent(4, $listings->mapWithKeys(fn (array $listing) => [$listing['id'] => $listing['authored']['name']])->all()),
        ]);
    }

    /**
     * The mod list, searched, filtered, sorted and paged here. Its state is in the query string,
     * so a filtered list can be shared: q, sort, game, loader, tag and type (comma lists), per, page.
     */
    public function index(Request $request): Response
    {
        $snapshot = ContentIndex::snapshot();
        $ratings = ModSocial::ratings();
        $mods = collect($snapshot['listings'])
            ->map(fn (array $listing) => [...$this->summary($listing), 'rating' => $ratings[$listing['id']] ?? null])
            ->values();
        $gameVersions = $this->gameVersions($snapshot);
        $list = fn (string $name) => array_values(array_filter(explode(',', (string) $request->query($name, ''))));
        $sort = (string) $request->query('sort', 'relevance');
        $per = (int) $request->query('per', 20);
        $per = in_array($per, [10, 20, 50], true) ? $per : 20;

        $results = ModSearch::results($mods, [
            'query' => (string) $request->query('q', ''),
            'sort' => in_array($sort, ModSearch::SORTS, true) ? $sort : 'relevance',
            'gameRevision' => $gameVersions->firstWhere('label', (string) $request->query('game'))['revision'] ?? null,
            'loaders' => $list('loader'),
            'tags' => $list('tag'),
            'types' => $list('type'),
        ]);
        // A shared link can name a page the list no longer has.
        $page = min(max(1, (int) $request->query('page', 1)), max(1, (int) ceil($results->count() / $per)));

        return Inertia::render('Mods/Index', [
            'mods' => new LengthAwarePaginator($results->forPage($page, $per)->values(), $results->count(), $per, $page, ['path' => $request->url()]),
            // What each filter option matches across the whole index, as the list shows beside it.
            'facets' => [
                'total' => $mods->count(),
                'tags' => $mods->pluck('tags')->flatten()->countBy()->all(),
                'loaders' => $mods->map(fn (array $mod) => $mod['loader'] ?? ModSearch::NO_LOADER)->countBy()->all(),
                'types' => $mods->countBy('type')->all(),
            ],
            'tagNames' => $this->tagNames($snapshot),
            'gameVersions' => $gameVersions,
        ]);
    }

    /**
     * The listings the user controls the release repository of, the same check that gates editing.
     */
    public function mine(Request $request): Response
    {
        $user = $request->user();
        $snapshot = ContentIndex::snapshot();

        // ponytail: one GitHub lookup per listing, concurrent and cached per user; past a few
        // hundred listings, ask GitHub for the user's own repositories instead.
        $roles = Cache::remember("my-mods:{$user->id}", 300, fn () => ListingOwnership::roles(
            $user,
            collect($snapshot['listings'])
                ->mapWithKeys(fn (array $listing) => [$listing['id'] => ListingOwnership::repository($listing['authored'])])
                ->filter()
                ->all(),
        ));

        $ratings = ModSocial::ratings();

        // Kept for the public profile, which cannot ask GitHub on a visitor's behalf.
        $ids = array_map('strval', array_keys($roles));

        if ($ids !== ($user->mod_ids ?? [])) {
            $user->forceFill(['mod_ids' => $ids])->save();
        }

        $crashes = $this->crashHints(array_map('strval', array_keys($roles)));

        return Inertia::render('Mods/Mine', [
            'mods' => collect($snapshot['listings'])
                ->filter(fn (array $listing) => isset($roles[$listing['id']]))
                ->map(fn (array $listing) => [
                    ...$this->summary($listing),
                    'rating' => $ratings[$listing['id']] ?? null,
                    'role' => $roles[$listing['id']],
                    'crashes' => $crashes[$listing['id']] ?? null,
                ])
                ->values(),
            'tagNames' => $this->tagNames($snapshot),
        ]);
    }

    /**
     * Failed launches the desktop app blamed on each of these mods in the last 30 days: how many,
     * by version, and the mods most often on alongside, how many people sent them and on which game
     * builds. Managers see these on My mods; a mod's page shows them once enough people agree.
     *
     * @param  list<string>  $ids
     * @return array<string, array{total: int, reporters: int, versions: list<array{version: string, count: int}>, alongside: list<array{mod: string, count: int}>, games: list<string>}>
     */
    private function crashHints(array $ids): array
    {
        // ponytail: the newest 2000 hints per page load; aggregate daily if mods get that many.
        return DB::table('crash_hints')
            ->whereIn('listing_id', $ids)
            ->where('created_at', '>=', now()->subDays(30))
            ->latest('id')
            ->limit(2000)
            ->get(['listing_id', 'version', 'game_version', 'alongside', 'reporter'])
            ->groupBy('listing_id')
            ->map(fn (Collection $hints) => [
                'total' => $hints->count(),
                'reporters' => $hints->pluck('reporter')->filter()->unique()->count(),
                'versions' => array_values($hints->countBy('version')->sortDesc()
                    ->map(fn (int $count, string $version) => ['version' => $version, 'count' => $count])->all()),
                'alongside' => array_values($hints->flatMap(fn (object $hint) => array_map(
                    fn (string $pin) => explode('@', $pin)[0],
                    json_decode($hint->alongside, true) ?: [],
                ))->countBy()->sortDesc()->take(3)
                    ->map(fn (int $count, string $mod) => ['mod' => $mod, 'count' => $count])->all()),
                'games' => array_values($hints->pluck('game_version')->filter()->countBy()->sortDesc()->keys()->take(3)->map(fn ($game) => (string) $game)->all()),
            ])
            ->all();
    }

    /**
     * Failed launches the desktop app blamed on the mod, for its page, once enough people agree:
     * at least five in 30 days from at least three different reporters. Null until then, so one
     * person cannot make a mod look broken.
     *
     * @param  Collection<string, string>  $names
     * @return array{total: int, versions: list<array{version: string, count: int}>, alongside: list<array{id: string, name: string, count: int}>, games: list<string>}|null
     */
    public function problems(string $id, Collection $names): ?array
    {
        $hints = $this->crashHints([$id])[$id] ?? null;

        if ($hints === null || $hints['total'] < 5 || $hints['reporters'] < 3) {
            return null;
        }

        return [
            'total' => $hints['total'],
            'versions' => $hints['versions'],
            'alongside' => array_map(fn (array $other) => ['id' => $other['mod'], 'name' => $names[$other['mod']] ?? $other['mod'], 'count' => $other['count']], $hints['alongside']),
            'games' => $hints['games'],
        ];
    }

    public function show(Request $request, string $id): Response
    {
        $snapshot = ContentIndex::snapshot();
        $listings = collect($snapshot['listings']);
        $listing = $listings->firstWhere('id', $id) ?? abort(404);
        $authored = $listing['authored'];
        $images = collect($authored['images']['description'] ?? [])->pluck('url', 'id');
        $listingNames = $listings->mapWithKeys(fn (array $listing) => [$listing['id'] => $listing['authored']['name']]);
        $listingIcons = $listings->mapWithKeys(fn (array $listing) => [$listing['id'] => $listing['authored']['images']['icon']['url'] ?? null]);

        return Inertia::render('Mods/Show', [
            'problems' => $this->problems($listing['id'], $listingNames),
            'mod' => [
                'id' => $listing['id'],
                'type' => $authored['type'],
                'name' => $authored['name'],
                'authors' => $authored['authors'] ?? [],
                'abstract' => $authored['abstract'] ?? null,
                'description' => $this->markdown($authored['description'] ?? '', $images),
                'license' => $authored['license'] ?? null,
                'tags' => $authored['tags'] ?? [],
                'icon' => $authored['images']['icon']['url'] ?? null,
                'links' => $authored['links'] ?? [],
                // Screenshots and other description images, for the gallery.
                'images' => $images->filter(fn (string $url) => preg_match('#^https?://#', $url) === 1)->values(),
                'downloads' => $listing['downloads']['total'] ?? 0,
                'published_at' => $listing['published_at'],
                'updated_at' => $listing['updated_at'],
                'releases' => $this->releases($listing)->map(fn (array $release) => [
                    'version' => $release['version'],
                    'status' => $release['release_status'],
                    'date' => $release['release_date'],
                    'game_min' => $release['game_min'] ?? null,
                    'game_min_revision' => $release['game_min_revision'] ?? null,
                    'download_url' => $release['download']['url'],
                    'download_size' => $release['download']['size'] ?? null,
                    'mirrors' => $release['download']['mirrors'] ?? [],
                    'loader' => isset($release['loader']) ? [
                        'id' => $release['loader']['id'],
                        'name' => $listingNames[$release['loader']['id']] ?? null,
                        'icon' => $listingIcons[$release['loader']['id']] ?? null,
                        'min' => $release['loader']['min'] ?? null,
                    ] : null,
                    // An entry names one mod, or with any_of several, any one of which will do (RFC 0031).
                    'dependencies' => collect($release['dependencies'] ?? [])->map(fn (array $dependency) => [
                        ...$this->relatedMod($dependency['id'] ?? null, $dependency, $listingNames, $listingIcons),
                        'kind' => $dependency['kind'],
                        'any_of' => isset($dependency['any_of'])
                            ? array_map(fn (array $alternative) => $this->relatedMod($alternative['id'], $alternative, $listingNames, $listingIcons), $dependency['any_of'])
                            : null,
                    ]),
                    'changelog' => isset($release['changelog_text'])
                        ? $this->markdown($release['changelog_text'], $images)
                        : null,
                    'changelog_url' => $release['changelog'] ?? null,
                ])->values(),
            ],
            // Listings whose newest release needs this one, as its loader or a required dependency,
            // with the versions of this one they accept.
            'dependents' => $listings
                ->map(function (array $other) use ($id) {
                    $latest = $this->latestRelease($other);
                    $needs = ($latest['loader']['id'] ?? null) === $id
                        ? ['kind' => 'loader', 'min' => $latest['loader']['min'] ?? null, 'max' => null]
                        : collect($latest['dependencies'] ?? [])
                            ->where('kind', 'required')
                            // This mod itself, or one of its alternatives, with the bounds that name it.
                            ->map(function (array $dependency) use ($id) {
                                $alternative = collect($dependency['any_of'] ?? [])->firstWhere('id', $id);

                                return match (true) {
                                    ($dependency['id'] ?? null) === $id => $dependency,
                                    $alternative !== null => [...$alternative, 'kind' => $dependency['kind']],
                                    default => null,
                                };
                            })
                            ->filter()
                            ->first();

                    return $needs === null ? null : [
                        'id' => $other['id'],
                        'name' => $other['authored']['name'],
                        'icon' => $other['authored']['images']['icon']['url'] ?? null,
                        'kind' => $needs['kind'],
                        'min' => $needs['min'] ?? null,
                        'max' => $needs['max'] ?? null,
                        'downloads' => $other['downloads']['total'] ?? 0,
                    ];
                })
                ->filter()
                ->sortByDesc('downloads')
                ->map(fn (array $dependent) => Arr::except($dependent, 'downloads'))
                ->values(),
            'tagNames' => $this->tagNames($snapshot),
            'gameVersions' => $this->gameVersions($snapshot),
            'following' => $request->user()?->isFollowing('mod', $id) ?? false,
            'dependencyTree' => $this->dependencyTree($id, $listings->keyBy('id')),
            'dependentTree' => $this->dependentTree($id, $listings->keyBy('id')),
            'stats' => $this->stats($listing),
            // The tab a link opens, such as a notification's link to a comment.
            'tab' => in_array($request->query('tab'), ['gallery', 'dependents', 'releases', 'stats', 'reviews', 'comments'], true) ? $request->query('tab') : null,
            // Adds reviews and comments.
            ...ModSocial::forListing($id, $request->user()),
        ]);
    }

    /**
     * @param  Listing  $listing
     * @return Collection<int, Release>
     */
    private function releases(array $listing): Collection
    {
        return collect($listing['releases'] ?? [])->sortByDesc('release_date')->values();
    }

    /**
     * What a mod card shows.
     *
     * @param  Listing  $listing
     * @return array<string, mixed>
     */
    public function summary(array $listing): array
    {
        $latest = $this->latestRelease($listing);

        return [
            'id' => $listing['id'],
            'type' => $listing['authored']['type'],
            'name' => $listing['authored']['name'],
            'authors' => $listing['authored']['authors'] ?? [],
            'abstract' => $listing['authored']['abstract'] ?? null,
            'tags' => $listing['authored']['tags'] ?? [],
            'icon' => $listing['authored']['images']['icon']['url'] ?? null,
            'downloads' => $listing['downloads']['total'] ?? 0,
            'updated_at' => $listing['updated_at'],
            // Server-side, so the server render and the browser agree.
            'updated_ago' => Carbon::parse($listing['updated_at'])->diffForHumans(),
            'version' => $latest['version'] ?? null,
            // What the newest release needs, for the mod list's filters.
            'loader' => $latest['loader']['id'] ?? null,
            'game_min' => $latest['game_min'] ?? null,
            'game_min_revision' => $latest['game_min_revision'] ?? null,
        ];
    }

    /**
     * The listing's total downloads by day, as noted since the site began keeping them, with
     * today's from the index; and its average rating after each day that brought reviews.
     *
     * @param  Listing  $listing
     * @return array{downloads: list<array{date: string, value: int}>, rating: list<array{date: string, value: float, count: int}>}
     */
    private function stats(array $listing): array
    {
        $downloads = DB::table('download_stats')->where('listing_id', $listing['id'])->orderBy('date')->get()
            ->map(fn (object $row) => ['date' => (string) $row->date, 'value' => (int) $row->downloads])
            ->keyBy('date');
        $downloads[now()->toDateString()] = ['date' => now()->toDateString(), 'value' => (int) ($listing['downloads']['total'] ?? 0)];

        $rating = [];
        $sum = 0;
        $count = 0;

        foreach (Review::where('listing_id', $listing['id'])->oldest()->get(['rating', 'created_at'])->groupBy(fn (Review $review) => $review->created_at->toDateString()) as $date => $reviews) {
            $sum += $reviews->sum('rating');
            $count += $reviews->count();
            $rating[] = ['date' => (string) $date, 'value' => round($sum / $count, 2), 'count' => $count];
        }

        return ['downloads' => array_values($downloads->all()), 'rating' => $rating];
    }

    /**
     * Everything installing a listing pulls in: its newest release's loader and required
     * dependencies, then theirs, as a tree. A mod already shown higher up is marked rather than
     * expanded again, which also stops cycles. Conflicts between any two mods in the tree are
     * listed, since installing them together would not work.
     *
     * @param  Collection<string, Listing>  $listings  By id.
     * @return array{nodes: list<array<string, mixed>>, conflicts: list<array{a: string, b: string}>}
     */
    private function dependencyTree(string $id, Collection $listings): array
    {
        $seen = [$id => true];
        $names = $listings->map(fn (array $listing) => $listing['authored']['name']);

        $expand = function (string $id, int $depth) use (&$expand, &$seen, $listings, $names): array {
            $release = isset($listings[$id]) ? $this->latestRelease($listings[$id]) : null;

            if ($release === null || $depth > 8) {
                return [];
            }

            $needs = collect($release['dependencies'] ?? [])->where('kind', 'required')->values();

            if (isset($release['loader'])) {
                $needs->prepend(['id' => $release['loader']['id'], 'kind' => 'loader', 'min' => $release['loader']['min'] ?? null]);
            }

            return $needs->map(function (array $need) use (&$expand, &$seen, $listings, $names, $depth) {
                // Any one of several will do: listed, not expanded, since the player picks one.
                if (! isset($need['id'])) {
                    return [
                        'id' => null, 'name' => null, 'kind' => 'any_of', 'listed' => true, 'repeat' => false, 'children' => [],
                        'any_of' => array_map(fn (array $alternative) => ['id' => $alternative['id'], 'name' => $names[$alternative['id']] ?? null], $need['any_of'] ?? []),
                    ];
                }

                $repeat = isset($seen[$need['id']]);
                $seen[$need['id']] = true;

                return [
                    'id' => $need['id'],
                    'name' => $names[$need['id']] ?? null,
                    'kind' => $need['kind'],
                    'min' => $need['min'] ?? null,
                    'max' => $need['max'] ?? null,
                    'listed' => isset($listings[$need['id']]),
                    'repeat' => $repeat,
                    'children' => $repeat ? [] : $expand($need['id'], $depth + 1),
                ];
            })->all();
        };

        $nodes = array_values($expand($id, 1));
        $conflicts = [];

        foreach (array_keys($seen) as $member) {
            $release = isset($listings[$member]) ? $this->latestRelease($listings[$member]) : null;

            foreach ($release['dependencies'] ?? [] as $dependency) {
                if ($dependency['kind'] === 'conflict' && isset($dependency['id'], $seen[$dependency['id']])) {
                    $conflicts[] = ['a' => $names[$member] ?? $member, 'b' => $names[$dependency['id']] ?? $dependency['id']];
                }
            }
        }

        return ['nodes' => $nodes, 'conflicts' => $conflicts];
    }

    /**
     * Everything that needs a listing: the mods whose newest release needs it as their loader or
     * a required mod (or one of its alternatives), then the mods that need those, as a tree. A
     * mod already shown higher up is marked rather than expanded again, which also stops cycles.
     * Most downloaded first at each level.
     *
     * @param  Collection<string, Listing>  $listings  By id.
     * @return list<array<string, mixed>>
     */
    private function dependentTree(string $id, Collection $listings): array
    {
        // Who needs whom, from every listing's newest release.
        $neededBy = [];

        foreach ($listings as $other) {
            $release = $this->latestRelease($other);

            if (isset($release['loader']['id'])) {
                $neededBy[$release['loader']['id']][] = ['id' => $other['id'], 'kind' => 'loader', 'min' => $release['loader']['min'] ?? null, 'max' => null];
            }

            foreach ($release['dependencies'] ?? [] as $dependency) {
                if ($dependency['kind'] !== 'required') {
                    continue;
                }

                foreach (isset($dependency['id']) ? [$dependency] : ($dependency['any_of'] ?? []) as $need) {
                    $neededBy[$need['id']][] = ['id' => $other['id'], 'kind' => 'required', 'min' => $need['min'] ?? null, 'max' => $need['max'] ?? null];
                }
            }
        }

        $seen = [$id => true];
        $expand = function (string $id, int $depth) use (&$expand, &$seen, $neededBy, $listings): array {
            if ($depth > 8) {
                return [];
            }

            return array_values(collect($neededBy[$id] ?? [])
                ->unique('id')
                ->sortByDesc(fn (array $dependent) => $listings[$dependent['id']]['downloads']['total'] ?? 0)
                ->map(function (array $dependent) use (&$expand, &$seen, $listings, $depth) {
                    $repeat = isset($seen[$dependent['id']]);
                    $seen[$dependent['id']] = true;

                    return [
                        ...$dependent,
                        'name' => $listings[$dependent['id']]['authored']['name'] ?? null,
                        'listed' => true,
                        'repeat' => $repeat,
                        'children' => $repeat ? [] : $expand($dependent['id'], $depth + 1),
                    ];
                })
                ->all());
        };

        return $expand($id, 1);
    }

    /**
     * A mod another one names, with its name and icon when the index lists it.
     *
     * @param  array{min?: string, max?: string}  $bounds
     * @param  Collection<string, string>  $names
     * @param  Collection<string, string|null>  $icons
     * @return array{id: string|null, name: string|null, icon: string|null, min: string|null, max: string|null}
     */
    private function relatedMod(?string $id, array $bounds, Collection $names, Collection $icons): array
    {
        return [
            'id' => $id,
            // The listed mod's name, or null when the index does not list it.
            'name' => $id === null ? null : ($names[$id] ?? null),
            'icon' => $id === null ? null : ($icons[$id] ?? null),
            'min' => $bounds['min'] ?? null,
            'max' => $bounds['max'] ?? null,
        ];
    }

    /**
     * Newest stable release, falling back to the newest of any status.
     *
     * @param  Listing  $listing
     * @return Release|null
     */
    private function latestRelease(array $listing): ?array
    {
        $releases = $this->releases($listing);

        return $releases->firstWhere('release_status', 'stable') ?? $releases->first();
    }

    /**
     * Builds the game has shipped, newest first, with the revision releases compare by. Month
     * forms such as 2026.7 carry no revision and are left out.
     *
     * @param  Snapshot  $snapshot
     * @return Collection<int, array{label: string, revision: int}>
     */
    private function gameVersions(array $snapshot): Collection
    {
        return collect(array_reverse($snapshot['game_versions']['versions'] ?? []))
            ->filter(fn (string $version) => preg_match('/^\d{4}\.\d+\.\d+\.\d+$/', $version) === 1)
            ->map(fn (string $version) => ['label' => $version, 'revision' => (int) Str::afterLast($version, '.')])
            ->values();
    }

    /**
     * @param  Snapshot  $snapshot
     * @return array<string, string>
     */
    public function tagNames(array $snapshot): array
    {
        return collect($snapshot['tags']['mod'] ?? [])->pluck('name', 'tag')->all();
    }

    /**
     * Index content is third-party, so raw HTML and unsafe links are stripped.
     *
     * @param  Collection<string, string>  $images
     */
    public function markdown(string $text, Collection $images): string
    {
        $text = preg_replace_callback(
            '/ksa-image:([\w.-]+)/',
            fn (array $match) => $images[$match[1]] ?? $match[0],
            $text,
        );

        return Str::markdown($text, ['html_input' => 'strip', 'allow_unsafe_links' => false]);
    }

    /**
     * A changelog's first line of substance, as plain text: headings and bare version lines are
     * skipped, as are compatibility notes, which say what a release needs rather than what it
     * changed; list markers, emphasis and links are stripped.
     */
    private function firstLine(?string $markdown): ?string
    {
        // UTF-8 mode throughout: without /u, \R also matches the byte 0x85, which is half of
        // characters such as Ņ (C5 85), and the cut text then fails to encode as JSON.
        foreach (preg_split('/\R/u', (string) $markdown) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#') || preg_match('/^\[?v?\d+\.\d+/u', $line)) {
                continue;
            }

            $text = trim((string) preg_replace(
                ['/^([-*+]|\d+\.)\s+/u', '/!\[[^\]]*\]\([^)]*\)/u', '/\[([^\]]*)\]\([^)]*\)/u', '/[*_`]/u'],
                ['', '', '$1', ''],
                $line,
            ));

            if ($text !== '' && ! preg_match('/^(requires|tested on|compatible with)\s*:/iu', $text)) {
                return Str::limit($text, 200);
            }
        }

        return null;
    }

    /**
     * "Today", "Yesterday", or the date, as the release log's day markers read.
     */
    private function dayLabel(Carbon $date): string
    {
        return match (true) {
            $date->isToday() => 'Today',
            $date->isYesterday() => 'Yesterday',
            default => $date->format('M j'),
        };
    }
}
