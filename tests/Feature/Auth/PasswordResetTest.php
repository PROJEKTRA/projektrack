<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Tests\Feature\Auth;

use App\Http\Middleware\UniformResponseTime;
use App\Models\User;
use App\Notifications\ResetPasswordLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Laravel\Fortify\Features;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessFortifyHas(Features::resetPasswords());
    }

    public function test_reset_password_link_screen_can_be_rendered()
    {
        $response = $this->get(route('password.request'));

        $response->assertOk();
    }

    public function test_reset_password_link_can_be_requested()
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post(route('password.email'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPasswordLink::class);
    }

    public function test_reset_password_screen_can_be_rendered()
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post(route('password.email'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPasswordLink::class, function ($notification) {
            $response = $this->get(route('password.reset', $notification->token));

            $response->assertOk();

            return true;
        });
    }

    public function test_password_can_be_reset_with_valid_token()
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post(route('password.email'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPasswordLink::class, function ($notification) use ($user) {
            $response = $this->post(route('password.update'), [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'quiet river under amber light',
                'password_confirmation' => 'quiet river under amber light',
            ]);

            $response
                ->assertSessionHasNoErrors()
                ->assertRedirect(route('login'));

            return true;
        });
    }

    /** The token of the link the user received. */
    private function linkToken(User $user): string
    {
        Notification::fake();
        $this->post(route('password.email'), ['email' => $user->email]);
        $token = '';
        Notification::assertSentTo($user, ResetPasswordLink::class, function (ResetPasswordLink $notification) use (&$token): bool {
            $token = $notification->token;

            return true;
        });

        return $token;
    }

    public function test_a_link_older_than_60_minutes_no_longer_resets_the_password(): void
    {
        $user = User::factory()->create();
        $hash = $user->password;
        $token = $this->linkToken($user);
        $this->travel(61)->minutes();

        $this->post(route('password.update'), [
            'token' => $token, 'email' => $user->email, 'password' => 'quiet river under amber light', 'password_confirmation' => 'quiet river under amber light',
        ])->assertSessionHasErrors('email');
        $this->assertSame($hash, $user->refresh()->password);
    }

    public function test_the_reset_page_says_so_when_the_link_has_expired_instead_of_offering_the_form(): void
    {
        $user = User::factory()->create();
        $token = $this->linkToken($user);

        $this->travel(59)->minutes();
        $this->get(route('password.reset', ['token' => $token, 'email' => $user->email]))
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('auth/ResetPassword')->where('expired', false)->where('token', $token));

        $this->travel(2)->minutes();
        $this->get(route('password.reset', ['token' => $token, 'email' => $user->email]))
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('expired', true)->where('token', ''));
    }

    public function test_a_used_link_has_expired_and_an_unknown_address_looks_the_same(): void
    {
        $user = User::factory()->create();
        $token = $this->linkToken($user);
        $this->post(route('password.update'), [
            'token' => $token, 'email' => $user->email, 'password' => 'quiet river under amber light', 'password_confirmation' => 'quiet river under amber light',
        ])->assertSessionHasNoErrors();

        $this->get(route('password.reset', ['token' => $token, 'email' => $user->email]))->assertInertia(fn (AssertableInertia $page) => $page->where('expired', true));
        $this->get(route('password.reset', ['token' => $token, 'email' => 'nobody@example.test']))->assertInertia(fn (AssertableInertia $page) => $page->where('expired', true));
    }

    /** Seconds a request takes. */
    private function timed(callable $request): float
    {
        $start = microtime(true);
        $request();

        return microtime(true) - $start;
    }

    public function test_the_reset_page_and_the_reset_take_the_same_minimum_time_for_any_address(): void
    {
        $user = User::factory()->create();
        $token = $this->linkToken($user);
        // Less a little for the coarse sleep timer of some systems.
        $minimum = UniformResponseTime::MICROSECONDS / 1_000_000 - 0.02;

        // A known address with a wrong token, an unknown address, and the form sent with a wrong token.
        $this->assertGreaterThanOrEqual($minimum, $this->timed(fn () => $this->get(route('password.reset', ['token' => $token.'x', 'email' => $user->email]))->assertOk()));
        $this->assertGreaterThanOrEqual($minimum, $this->timed(fn () => $this->get(route('password.reset', ['token' => $token, 'email' => 'nobody@example.test']))->assertOk()));
        $this->assertGreaterThanOrEqual($minimum, $this->timed(fn () => $this->post(route('password.update'), [
            'token' => 'wrong', 'email' => 'nobody@example.test', 'password' => 'quiet river under amber light', 'password_confirmation' => 'quiet river under amber light',
        ])));
    }

    public function test_the_reset_page_and_the_reset_are_limited_per_address(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->get(route('password.reset', ['token' => 'guess'.$i, 'email' => 'nobody@example.test']))->assertOk();
        }
        $this->get(route('password.reset', ['token' => 'guess', 'email' => 'nobody@example.test']))->assertTooManyRequests();
        $this->post(route('password.update'), ['token' => 'guess', 'email' => 'nobody@example.test', 'password' => 'x', 'password_confirmation' => 'x'])->assertTooManyRequests();
    }

    public function test_an_address_sent_as_a_list_is_an_expired_link_not_an_error(): void
    {
        $this->get('/reset-password/token?email[]=a@example.test')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('expired', true));
    }

    public function test_password_cannot_be_reset_with_invalid_token(): void
    {
        $user = User::factory()->create();

        $response = $this->post(route('password.update'), [
            'token' => 'invalid-token',
            'email' => $user->email,
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ]);

        $response->assertSessionHasErrors('email');
    }
}
