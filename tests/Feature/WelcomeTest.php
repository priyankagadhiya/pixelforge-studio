<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

it('shows the landing page to guests with the starting credit', function () {
    config(['billing.starting_balance' => '0.25']);

    $this->get(route('home'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Welcome')
            ->where('startingCredit', '$0.25')
            ->where('auth.user', null));
});

it('shows the landing page to signed-in users', function () {
    config(['billing.starting_balance' => '0.10']);

    $this->actingAs(User::factory()->create())
        ->get(route('home'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Welcome')
            ->where('startingCredit', '$0.10')
            ->has('auth.user'));
});

it('offers log in and register to guests and generate to signed-in users', function () {
    $source = (string) file_get_contents(resource_path('js/pages/Welcome.vue'));

    expect($source)->toContain('v-if="page.props.auth.user"')
        ->and($source)->toContain('<Link :href="generate()">Generate</Link>')
        ->and($source)->toContain('<Link :href="login()">Log in</Link>')
        ->and($source)->toContain('<Link :href="register()">Register</Link>');
});

it('has no starter kit or external links', function () {
    $source = (string) file_get_contents(resource_path('js/pages/Welcome.vue'));

    expect($source)->not->toMatch('/https?:\/\//i')
        ->and($source)->not->toMatch('/laravel|laracasts/i');
});
