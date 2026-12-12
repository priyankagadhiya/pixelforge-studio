<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/AdminHelpers.php';

beforeEach(function () {
    $this->travelTo(now()->setTime(12, 0));
});

describe('who can open the report', function () {
    it('answers 404, not a login redirect, to a guest', function () {
        $this->get(route('admin.report'))->assertNotFound();
    });

    it('answers 404, not 403, to a signed-in user who is not an admin', function () {
        $this->actingAs(User::factory()->create())->get(route('admin.report'))->assertNotFound();
    });

    it('shows the page to an admin', function () {
        $this->actingAs(admin())
            ->get(route('admin.report'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/Report')
                ->where('range.from', now()->subDays(29)->format('Y-m-d'))
                ->where('range.to', now()->format('Y-m-d'))
                ->has('days', 30));
    });

    it('stops answering once the admin is revoked', function () {
        $user = admin();
        $this->artisan('admin:revoke', ['email' => $user->email])->assertSuccessful();

        $this->actingAs($user->refresh())->get(route('admin.report'))->assertNotFound();
    });
});

describe('how an admin is made', function () {
    it('is never set by registration', function () {
        $this->post(route('register.store'), [
            'name' => 'Sneaky',
            'email' => 'sneaky@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'is_admin' => '1',
        ]);

        expect(User::query()->where('email', 'sneaky@example.com')->first()?->is_admin)->toBeFalse();
    });

    it('is never set by mass assignment or the profile form', function () {
        $user = User::factory()->create();

        $user->fill(['is_admin' => true]);
        expect($user->is_admin)->not->toBeTrue();

        $this->actingAs($user)->patch(route('profile.update'), [
            'name' => $user->name,
            'email' => $user->email,
            'is_admin' => '1',
        ]);

        expect($user->refresh()->is_admin)->toBeFalse();
    });

    it('is set only by admin:grant, for an existing account', function () {
        $user = User::factory()->create();

        $this->artisan('admin:grant', ['email' => $user->email])->expectsOutputToContain('is now an admin')->assertSuccessful();
        expect($user->refresh()->is_admin)->toBeTrue();

        $this->artisan('admin:revoke', ['email' => $user->email])->assertSuccessful();
        expect($user->refresh()->is_admin)->toBeFalse();
    });

    it('does not create an account for an unknown email', function () {
        $this->artisan('admin:grant', ['email' => 'nobody@example.com'])->assertFailed();

        expect(User::query()->where('email', 'nobody@example.com')->exists())->toBeFalse();
    });
});

describe('the date range', function () {
    it('takes a range in UTC days', function () {
        $this->actingAs(admin())
            ->get(route('admin.report', ['from' => '2026-12-01', 'to' => '2026-12-03']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('days.0.date', '2026-12-03')
                ->where('days.2.date', '2026-12-01')
                ->has('days', 3));
    });

    it('rejects a range that is backwards, in the future or longer than 92 days', function (array $query, string $field) {
        $this->actingAs(admin())
            ->get(route('admin.report', $query))
            ->assertSessionHasErrors($field);
    })->with([
        'backwards' => [['from' => '2026-12-05', 'to' => '2026-12-01'], 'from'],
        'future' => [fn () => ['from' => now()->format('Y-m-d'), 'to' => now()->addDay()->format('Y-m-d')], 'to'],
        'too long' => [['from' => '2026-01-01', 'to' => '2026-12-01'], 'from'],
        'not a date' => [['from' => 'yesterday'], 'from'],
    ]);

    it('accepts exactly 92 days', function () {
        $this->actingAs(admin())
            ->get(route('admin.report', ['from' => now()->subDays(91)->format('Y-m-d'), 'to' => now()->format('Y-m-d')]))
            ->assertOk();
    });
});
