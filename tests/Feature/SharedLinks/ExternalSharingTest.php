<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\SharedLink;
use App\Models\StoredFile;
use App\Models\Tenant;
use App\Models\User;
use App\Settings\Settings;
use App\SharedLinks\ExternalSharing;
use App\SharedLinks\SharedLinkRecipients;
use App\SharedLinks\SharedLinks;
use App\SharedLinks\SharedLinkTarget;
use App\SharedLinks\SharedLinkTargets;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\HttpFoundation\Response;

/*
 * BL-061: tenant policy for external sharing, the list of open links outside it and their revocation.
 */

/** A target whose links are mailed: the address of each link is kept here, as a module keeps it in its deliveries. */
class MailedFakeTarget implements SharedLinkRecipients, SharedLinkTarget
{
    /** @var array<string, string> link id => address */
    public array $to = [];

    public function type(): string
    {
        return 'mailed_fake';
    }

    public function module(): string
    {
        return 'core';
    }

    public function actions(): array
    {
        return ['view' => false];
    }

    public function find(string $id): ?Model
    {
        return StoredFile::withoutGlobalScopes()->find($id);
    }

    public function canShare(User $user, Model $object): bool
    {
        return true;
    }

    public function respond(SharedLink $link, Model $object, string $action, Request $request): Response
    {
        return response('ok');
    }

    public function recipients(array $linkIds): array
    {
        return array_intersect_key($this->to, array_flip($linkIds));
    }
}

function sharingFile(): StoredFile
{
    return StoredFile::query()->create([
        'disk' => 'local', 'storage_key' => Str::random(20), 'original_name' => 'offer.pdf', 'mime_type' => 'application/pdf',
        'size_bytes' => 1, 'sha256' => str_repeat('0', 64), 'scan_status' => 'skipped', 'context' => 'attachments',
    ]);
}

function sharingUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

/** Sets the allowed domains as the administrator does in Admin > Settings. */
function allowDomains(?string $domains): void
{
    $settings = app(Settings::class);
    $settings->save('core', [...$settings->values('core'), 'external_share_domains' => $domains], test()->admin);
}

/** A link mailed to $address, in the current tenant. */
function mailedLink(string $address, int $days = 30): SharedLink
{
    $made = app(SharedLinks::class)->create(test()->admin, 'mailed_fake', sharingFile()->id, null, days: $days);
    test()->mailTarget->to[$made['link']->id] = $address;

    return $made['link'];
}

beforeEach(function () {
    $this->admin = sharingUser('admin');
    $this->mailTarget = new MailedFakeTarget;
    app(SharedLinkTargets::class)->register($this->mailTarget);
    $this->withSession(['auth.password_confirmed_at' => time()]);
});

it('allows every address while no domain is set', function () {
    expect(app(ExternalSharing::class)->active())->toBeFalse()
        ->and(app(ExternalSharing::class)->allows('anyone@anywhere.example'))->toBeTrue();
    app(ExternalSharing::class)->ensure(['anyone@anywhere.example'], 'quote');
    mailedLink('anyone@anywhere.example');

    expect(app(ExternalSharing::class)->outside())->toBe([])
        ->and(AuditEntry::query()->where('action', 'external_sharing.refused')->count())->toBe(0);
});

it('reads the domains in any case, with at signs and common separators, and matches the domain exactly', function () {
    allowDomains("Customer.TEST, @partner.example;\n  sub.firm.example");
    $sharing = app(ExternalSharing::class);

    expect($sharing->domains())->toBe(['customer.test', 'partner.example', 'sub.firm.example'])
        ->and($sharing->allows('Buyer@CUSTOMER.test'))->toBeTrue()
        ->and($sharing->allows('buyer@partner.example'))->toBeTrue()
        ->and($sharing->allows('buyer@evil.example'))->toBeFalse()
        // No subdomain wildcard and no look-alike suffix.
        ->and($sharing->allows('buyer@mail.customer.test'))->toBeFalse()
        ->and($sharing->allows('buyer@notcustomer.test'))->toBeFalse()
        // Read differently by mail systems, so never allowed: a comment, quotes or a second at sign.
        ->and($sharing->allows('a@evil.example(x)@customer.test'))->toBeFalse()
        ->and($sharing->allows('"a@evil.example"@customer.test'))->toBeFalse()
        ->and($sharing->allows('a@evil.example@customer.test'))->toBeFalse()
        ->and($sharing->allows('buyer@customer.test.evil.example'))->toBeFalse()
        ->and($sharing->allows('customer.test'))->toBeFalse()
        ->and($sharing->allows('evil.example@customer.test@evil.example'))->toBeFalse();
});

it('keeps the setting a plain list of domains', function () {
    expect(fn () => allowDomains('customer.test, *.evil.example'))->toThrow(ValidationException::class)
        ->and(fn () => allowDomains(str_repeat('a', 1001)))->toThrow(ValidationException::class);

    allowDomains('customer.test');
    allowDomains('');

    expect(app(Settings::class)->get('core.external_share_domains'))->toBeNull();
});

it('refuses an address outside the policy, names the allowed domains and audits the domain, never the address', function () {
    allowDomains('customer.test');

    try {
        app(ExternalSharing::class)->ensure(['buyer@customer.test', 'spy@evil.example', 'x@other.example'], 'quote', $this->admin);
        $this->fail('Refusal expected.');
    } catch (ValidationException $e) {
        expect($e->errors()['recipients'][0])->toContain('customer.test');
    }

    $entry = AuditEntry::query()->where('action', 'external_sharing.refused')->sole();
    expect($entry->actor_id)->toBe($this->admin->id)
        ->and($entry->contextData())->toBe(['context' => 'quote', 'count' => 2, 'domains' => ['evil.example', 'other.example']])
        ->and($entry->context)->not->toContain('spy@');
});

it('lists open links mailed outside the policy, newest first, and no others', function () {
    $first = mailedLink('first@evil.example');
    $this->travel(1)->minute();
    $second = mailedLink('second@other.example');
    mailedLink('buyer@customer.test');
    $revoked = mailedLink('gone@evil.example');
    app(SharedLinks::class)->revoke($revoked, $this->admin);
    $expired = mailedLink('late@evil.example', days: 1);
    $unaddressed = app(SharedLinks::class)->create($this->admin, 'mailed_fake', sharingFile()->id, null)['link'];

    // Off: nothing is outside.
    expect(app(ExternalSharing::class)->outside())->toBe([]);

    allowDomains('customer.test');
    $this->travel(2)->days();
    $report = app(ExternalSharing::class)->report();

    expect($report['domains'])->toBe(['customer.test'])
        ->and($report['total'])->toBe(2)
        ->and(array_column($report['links'], 'id'))->toBe([$second->id, $first->id])
        ->and($report['links'][0])->toMatchArray(['type' => 'mailed_fake', 'recipient' => 'second@other.example', 'created_by' => $this->admin->name])
        ->and(json_encode($report))->not->toContain($unaddressed->id);
});

it('revokes one link outside the policy, audited, and nothing that is allowed', function () {
    allowDomains('customer.test');
    $outside = mailedLink('spy@evil.example');
    $allowed = mailedLink('buyer@customer.test');

    expect(app(ExternalSharing::class)->revoke($this->admin, $allowed->id))->toBe(0)
        ->and($allowed->fresh()->revoked_at)->toBeNull();

    expect(app(ExternalSharing::class)->revoke($this->admin, $outside->id))->toBe(1)
        ->and($outside->fresh()->revoked_at)->not->toBeNull()
        ->and($outside->fresh()->revoked_by)->toBe($this->admin->id)
        ->and(AuditEntry::query()->where('action', 'shared_links.revoked')->where('subject_id', $outside->id)->count())->toBe(1);
});

it('revokes all links outside the policy and records the count', function () {
    allowDomains('customer.test');
    $one = mailedLink('a@evil.example');
    $two = mailedLink('b@other.example');
    $allowed = mailedLink('buyer@customer.test');

    expect(app(ExternalSharing::class)->revoke($this->admin))->toBe(2)
        ->and($one->fresh()->revoked_at)->not->toBeNull()
        ->and($two->fresh()->revoked_at)->not->toBeNull()
        ->and($allowed->fresh()->revoked_at)->toBeNull()
        ->and(AuditEntry::query()->where('action', 'shared_links.revoked')->count())->toBe(2)
        ->and(AuditEntry::query()->where('action', 'external_sharing.revoked_outside')->sole()->contextData())->toBe(['count' => 2])
        ->and(app(ExternalSharing::class)->revoke($this->admin))->toBe(0)
        ->and(AuditEntry::query()->where('action', 'external_sharing.revoked_outside')->count())->toBe(1);
});

it('shows and revokes in Admin > External sharing for who manages settings', function () {
    $this->withoutVite();
    allowDomains('customer.test');
    $outside = mailedLink('spy@evil.example');

    $this->actingAs($this->admin)->get('/admin/external-sharing')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('admin/ExternalSharing')
            ->where('domains', ['customer.test'])->where('total', 1)->where('links.0.recipient', 'spy@evil.example'));

    $this->actingAs($this->admin)->post("/admin/external-sharing/{$outside->id}/revoke")->assertRedirect();
    expect($outside->fresh()->revoked_at)->not->toBeNull();

    // Revoked: the same request is a 404 now.
    $this->actingAs($this->admin)->post("/admin/external-sharing/{$outside->id}/revoke")->assertNotFound();
});

it('keeps the screen and the revocation from people without the settings permission', function (string $role) {
    allowDomains('customer.test');
    $outside = mailedLink('spy@evil.example');
    $user = sharingUser($role);

    $this->actingAs($user)->get('/admin/external-sharing')->assertForbidden();
    $this->actingAs($user)->post("/admin/external-sharing/{$outside->id}/revoke")->assertForbidden();
    $this->actingAs($user)->post('/admin/external-sharing/revoke')->assertForbidden();
    expect($outside->fresh()->revoked_at)->toBeNull();
})->with(['employee', 'project_lead']);

it('never lists or revokes the links of another tenant', function () {
    allowDomains('customer.test');
    $foreign = app(TenantContext::class)->run(Tenant::factory()->create(), function (): SharedLink {
        $admin = User::factory()->create();
        $link = app(SharedLinks::class)->create($admin, 'mailed_fake', sharingFile()->id, null)['link'];
        test()->mailTarget->to[$link->id] = 'spy@evil.example';

        return $link;
    });
    $own = mailedLink('spy@evil.example');

    expect(array_column(app(ExternalSharing::class)->report()['links'], 'id'))->toBe([$own->id]);
    $this->actingAs($this->admin)->post("/admin/external-sharing/{$foreign->id}/revoke")->assertNotFound();
    $this->actingAs($this->admin)->post('/admin/external-sharing/revoke')->assertRedirect();

    expect($own->fresh()->revoked_at)->not->toBeNull()
        ->and(app(TenantContext::class)->run(Tenant::query()->findOrFail($foreign->tenant_id), fn () => SharedLink::query()->find($foreign->id)?->revoked_at))->toBeNull();
});

it('offers the same list and revocation through the REST API, with the admin scope and the permission', function () {
    allowDomains('customer.test');
    $outside = mailedLink('spy@evil.example');
    $secret = app(ApiTokens::class)->create($this->admin, 'sharing', ['core:admin'], 30)['secret'];

    $this->withToken($secret)->getJson('/api/v1/external-sharing')
        ->assertOk()->assertJsonPath('domains', ['customer.test'])->assertJsonPath('total', 1)->assertJsonPath('links.0.id', $outside->id);

    // A read scope is not enough, nor is a user without the permission.
    app('auth')->forgetGuards();
    $this->withToken(app(ApiTokens::class)->create($this->admin, 'read', ['core:read'], 30)['secret'])->getJson('/api/v1/external-sharing')->assertForbidden();
    $employee = sharingUser('employee');
    app('auth')->forgetGuards();
    $this->withToken(app(ApiTokens::class)->create($employee, 'sharing', ['core:admin'], 30)['secret'])->postJson('/api/v1/external-sharing/revoke')->assertForbidden();
    expect($outside->fresh()->revoked_at)->toBeNull();

    app('auth')->forgetGuards();
    $this->withToken($secret)->postJson("/api/v1/external-sharing/{$outside->id}/revoke")->assertOk()->assertJsonPath('revoked', 1);
    $this->withToken($secret)->postJson("/api/v1/external-sharing/{$outside->id}/revoke")->assertNotFound();
    $this->withToken($secret)->postJson('/api/v1/external-sharing/revoke')->assertOk()->assertJsonPath('revoked', 0);
});

it('judges mails by the policy of their own tenant only (BL-101)', function () {
    allowDomains('customer.test');
    app()->forgetScopedInstances();

    app(TenantContext::class)->run(Tenant::factory()->create(), function (): void {
        $sharing = app(ExternalSharing::class);
        // Another tenant has its own, empty policy: its mails are not held to ours, and nothing is audited for ours.
        expect($sharing->active())->toBeFalse()->and($sharing->allows('anyone@evil.example'))->toBeTrue();
        $sharing->ensure(['anyone@evil.example'], 'invoice');
        expect(AuditEntry::query()->where('action', 'external_sharing.refused')->count())->toBe(0);
    });
    app()->forgetScopedInstances();

    expect(app(ExternalSharing::class)->allows('anyone@evil.example'))->toBeFalse();
    expect(fn () => app(ExternalSharing::class)->ensure(['anyone@evil.example'], 'invoice', $this->admin))->toThrow(ValidationException::class);
    expect(AuditEntry::query()->where('action', 'external_sharing.refused')->count())->toBe(1);
});
