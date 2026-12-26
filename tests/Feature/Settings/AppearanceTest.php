<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Models\User;
use Inertia\Testing\AssertableInertia;

it('shows the program closer together on every device of who chose it, from the first moment (S-1816)', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $this->actingAs($user)->get('/settings/appearance')->assertDontSee('class="compact"', false);
    $this->put('/settings/appearance', ['compact' => 'perhaps'])->assertSessionHasErrors('compact');
    $this->put('/settings/appearance', ['compact' => true])->assertSessionHasNoErrors()->assertRedirect();

    $this->flushSession()->actingAs($user->fresh())->get('/settings/appearance')->assertSee('class="compact"', false)
        ->assertInertia(fn (AssertableInertia $p) => $p->where('auth.user.compact', true));
    expect($other->fresh()->compact)->toBeFalse();
    auth()->logout();
    $this->flushSession()->get('/login')->assertDontSee('class="compact"', false);
});
