<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Http\Middleware\KeepFlash;
use App\I18n\Strings;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;

/*
 * A live preview runs beside what the person does. It reads the session at its start and used to write
 * all of it back at its end: a question or a refusal that a save left meanwhile was gone, and a click
 * did nothing and said nothing (S-1703, S-1712).
 */

beforeEach(function () {
    // As installations keep it: only the database tells an ended session from a live one.
    config(['session.driver' => 'database']);
    foreach (['crm', 'projects', 'invoices'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->admin, Role::query()->where('key', 'admin')->firstOrFail());
    app()->forgetScopedInstances();
    // A page first, as in a browser: its session is the one the previews carry.
    $this->actingAs($this->admin)->get('/dashboard')->assertOk();
    $this->sessionId = session()->getId();
    $this->withCredentials()->withCookie(config('session.cookie'), $this->sessionId);
});

/** What storage holds for a session now, read past the copy a request has in memory. */
function storedSession(string $id): Store
{
    $store = clone session()->driver();
    $store->flush();
    $store->setId($id);
    $store->start();

    return $store;
}

function preview(): TestResponse
{
    return test()->postJson('/invoices/design-sample', ['layout' => 'custom']);
}

function lastActivity(string $id): int
{
    return (int) DB::table('sessions')->where('id', $id)->value('last_activity');
}

it('leaves what another request wrote to the session while a preview ran', function () {
    View::composer('invoices::invoice', function (): void {
        $save = storedSession($this->sessionId);
        $save->put('left_by_the_save', 'the question');
        $save->save();
    });

    preview()->assertOk()->assertCookieMissing(config('session.cookie'))->assertCookieMissing('XSRF-TOKEN');

    expect(storedSession($this->sessionId)->get('left_by_the_save'))->toBe('the question');
});

it('does not bring back a session that ended while a preview ran, nor its cookies', function () {
    $this->travel(100)->minutes();
    View::composer('invoices::invoice', fn () => DB::table('sessions')->where('id', $this->sessionId)->delete());

    preview()->assertOk()->assertCookieMissing(config('session.cookie'))->assertCookieMissing('XSRF-TOKEN');

    expect(DB::table('sessions')->where('id', $this->sessionId)->exists())->toBeFalse();
});

// Who types for hours sends previews only: the session must not run out under them.
it('keeps the session alive with previews, without writing what it holds', function () {
    $payload = fn (): mixed => DB::table('sessions')->where('id', $this->sessionId)->value('payload');
    $before = $payload();
    $start = lastActivity($this->sessionId);

    $this->travel(1)->minutes();
    preview()->assertOk()->assertCookieMissing(config('session.cookie'));
    expect(lastActivity($this->sessionId))->toBe($start);

    $this->travel(60)->minutes();
    preview()->assertOk()->assertCookie(config('session.cookie'), $this->sessionId)->assertCookie('XSRF-TOKEN');
    expect(lastActivity($this->sessionId))->toBe(now()->getTimestamp())->and($payload())->toBe($before);
});

// Signed in again by the "remember me" cookie: the new session is kept, or every preview would sign in anew.
it('keeps a session that begins while the preview is answered', function () {
    // What signing in does: a new session under a new id.
    View::composer('invoices::invoice', fn () => session()->migrate(true));

    preview()->assertOk()->assertCookie(config('session.cookie'), session()->getId());

    expect(session()->getId())->not->toBe($this->sessionId)->and(DB::table('sessions')->where('id', session()->getId())->exists())->toBeTrue();
});

it('writes nothing for a preview that is refused either', function () {
    $this->postJson('/invoices/01aaaaaaaaaaaaaaaaaaaaaaaa/draft-preview', [])->assertNotFound()->assertCookieMissing(config('session.cookie'));
});

it('still keeps the session of every other request, also after a preview', function () {
    preview()->assertOk();

    $this->travel(1)->minutes();
    $this->get('/dashboard')->assertOk()->assertCookie(config('session.cookie'));
    expect(lastActivity(session()->getId()))->toBe(now()->getTimestamp());
});

// What a page asks for beside the person's actions: a proposal can take a minute, the others are short (BL-168).
it('covers every live preview, every proposal of AI and what pages ask for on their own', function () {
    $covered = collect(Route::getRoutes())->filter(fn ($route): bool => in_array(KeepFlash::class, $route->gatherMiddleware(), true))->map->uri()->unique()->sort()->values()->all();

    expect($covered)->toEqualCanonicalizing([
        'admin/audit/export', 'admin/outside-people/data', 'admin/users/{user}/data', 'ai/requests/{asked}', 'help', 'me/tour', 'search', 'strings/signed-in/{chain}/{version}.json', 'strings/portal/{chain}/{version}.json', 'tasks/words',
        'invoices/design-sample', 'invoices/{invoice}/draft-preview', 'invoices/{invoice}/draft-totals', 'crm/companies/tax-case', 'projects/{project}/status-reports/{report}/suggest',
        'quotes/{quote}/draft-preview', 'service-reports/draft-preview', 'timesheets/improve',
        // The source of the Community edition has none of these.
        ...(is_dir(base_path('ee/modules')) ? ['command-window/documents', 'command-window/documents/picture', 'command-window/documents/proposal', 'command-window/proposal', 'command-window/run', 'planning/allocations/preview', 'quotes/{quote}/proposal', 'service-desk/requests/{item}/draft'] : []),
    ]);
});

it('leaves the session alone when the texts or a search are answered late (BL-168)', function (string $url) {
    $url = str_replace('CHAIN', implode('.', app(Strings::class)->chain('en')), $url);
    // Answered after a confirmation gave the session a new id: the old one must not come back with its cookie.
    $this->get($url, ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])->assertSuccessful()
        ->assertCookieMissing(config('session.cookie'))->assertCookieMissing('XSRF-TOKEN');
})->with(['/search?q=demo', '/strings/signed-in/CHAIN/0123456789abcdef.json', '/help?page=/dashboard']);
