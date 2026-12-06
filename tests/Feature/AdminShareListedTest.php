<?php

use App\Enums\Role;
use App\Models\Share;
use App\Models\User;
use App\Support\ContentIndex;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    Http::fake([
        ContentIndex::URL => Http::response(['tags' => [], 'listings' => []]),
        '*snapshot-vehicles.json' => Http::response(['vehicles' => [['id' => 'Edited', 'releases' => []]]]),
        '*snapshot-saves.json' => Http::response(status: 404),
    ]);
});

it('tells a listing in the index from one whose latest pull request was closed before it got there', function () {
    // In the index, with a later edit whose pull request was closed; and one that never merged.
    Share::factory()->create(['listing_id' => 'Edited', 'pull_request_url' => 'https://github.com/x/y/pull/2', 'pull_request_state' => 'closed']);
    Share::factory()->create(['listing_id' => 'Refused', 'pull_request_url' => 'https://github.com/x/y/pull/3', 'pull_request_state' => 'closed']);

    $this->actingAs(User::factory()->create(['role' => Role::Admin]))
        ->get('/admin/shares')
        ->assertInertia(fn (Assert $page) => $page->where('listings.data', fn ($listings) => collect($listings)->pluck('listed', 'listing_id')->sortKeys()->all() === ['Edited' => true, 'Refused' => false]));
});

it('pages the listings on the server, 25 at a time', function () {
    foreach (range(1, 30) as $n) {
        Share::factory()->create(['listing_id' => "Rover{$n}"]);
    }

    $admin = User::factory()->create(['role' => Role::Admin]);

    $this->actingAs($admin)->get('/admin/shares')->assertInertia(fn (Assert $page) => $page
        ->has('listings.data', 25)
        ->where('listings.total', 30)
        ->where('listings.last_page', 2));
    $this->actingAs($admin)->get('/admin/shares?page=2')->assertInertia(fn (Assert $page) => $page->has('listings.data', 5));
});
