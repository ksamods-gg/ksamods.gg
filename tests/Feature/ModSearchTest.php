<?php

use App\Support\ContentIndex;
use App\Support\ModSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

it('counts a missing, extra, wrong or swapped letter as one slip, and stops past the limit', function () {
    expect(ModSearch::editDistance('rocket', 'roket', 2))->toBe(1)
        ->and(ModSearch::editDistance('rocket', 'rockett', 2))->toBe(1)
        ->and(ModSearch::editDistance('rocket', 'racket', 2))->toBe(1)
        ->and(ModSearch::editDistance('rocket', 'rokcet', 2))->toBe(1)
        ->and(ModSearch::editDistance('rocket', 'banana', 1))->toBe(2);
});

it('finds words by their start best, with typing slips for less, and needs every word', function () {
    expect(ModSearch::fuzzyScore('kitten eng', 'Kitten Engineer Redux'))->toBe(1.0)
        ->and(ModSearch::fuzzyScore('rocet', 'Bigger Rockets'))->toBeGreaterThan(0.0)->toBeLessThan(1.0)
        ->and(ModSearch::fuzzyScore('enigneer', 'Kitten Engineer'))->toBeGreaterThan(0.0)
        ->and(ModSearch::fuzzyScore('rocket fuel', 'Bigger Rockets'))->toBe(0.0)
        ->and(ModSearch::fuzzyScore('car', 'Cat tools'))->toBe(0.0);
});

describe('the mod list', function () {
    beforeEach(function () {
        $this->withoutVite();
        $mod = fn (string $id, int $downloads, array $tags, ?string $loader, int $game, string $type = 'mod') => [
            'id' => $id, 'published_at' => '2026-01-01T00:00:00Z', 'updated_at' => '2026-0'.($downloads % 9 + 1).'-01T00:00:00Z',
            'authored' => ['type' => $type, 'name' => trim(preg_replace('/(?<!^)[A-Z]/', ' $0', $id)), 'tags' => $tags],
            'releases' => [array_filter(['version' => '1.0.0', 'release_status' => 'stable', 'release_date' => '2026-01-01T00:00:00Z', 'download' => ['url' => 'https://example.com/x.zip'],
                'game_min' => "2026.1.1.{$game}", 'game_min_revision' => $game, 'loader' => $loader ? ['id' => $loader] : null])],
            'downloads' => ['total' => $downloads],
        ];

        Http::fake([ContentIndex::URL => Http::response(['tags' => ['mod' => []], 'game_versions' => ['versions' => ['2026.1.1.5000', '2026.1.1.6000']], 'listings' => [
            $mod('BiggerRockets', 500, ['parts'], 'StarMap', 5000),
            $mod('RocketFuel', 50, ['parts', 'gameplay'], 'StarMap', 6000),
            $mod('FlightPanel', 900, ['user-interface'], null, 5000),
            $mod('StarMap', 2000, [], null, 5000, 'mod-loader'),
        ]])]);
    });

    it('searches with typing slips, ranking the best match first', function () {
        $this->get('/mods?q=rocet')->assertInertia(fn (Assert $page) => $page
            ->where('mods.total', 2)
            ->where('mods.data.0.id', 'BiggerRockets'));
    });

    it('filters by game build, loader, tag and type, and sorts', function () {
        $this->get('/mods?game=2026.1.1.5000&type=mod')->assertInertia(fn (Assert $page) => $page
            ->where('mods.data', fn ($mods) => collect($mods)->pluck('id')->all() === ['FlightPanel', 'BiggerRockets']));
        $this->get('/mods?loader=none&type=mod')->assertInertia(fn (Assert $page) => $page
            ->where('mods.data', fn ($mods) => collect($mods)->pluck('id')->all() === ['FlightPanel']));
        $this->get('/mods?tag=parts,gameplay')->assertInertia(fn (Assert $page) => $page
            ->where('mods.data', fn ($mods) => collect($mods)->pluck('id')->all() === ['RocketFuel']));
        $this->get('/mods?sort=name')->assertInertia(fn (Assert $page) => $page
            ->where('mods.data', fn ($mods) => collect($mods)->pluck('id')->all() === ['BiggerRockets', 'FlightPanel', 'RocketFuel', 'StarMap']));
    });

    it('pages on the server, counts each option across the whole index, and keeps a page past the end in range', function () {
        $this->get('/mods?per=10&page=1')->assertInertia(fn (Assert $page) => $page
            ->where('mods.per_page', 10)
            ->where('facets.total', 4)
            ->where('facets.tags', ['parts' => 2, 'gameplay' => 1, 'user-interface' => 1])
            ->where('facets.loaders', ['StarMap' => 2, 'none' => 2])
            ->where('facets.types', ['mod' => 3, 'mod-loader' => 1]));

        $this->get('/mods?per=10&page=9')->assertInertia(fn (Assert $page) => $page->where('mods.current_page', 1)->has('mods.data', 4));
    });
});
