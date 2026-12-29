<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Authorization\InvalidRoleChange;
use App\Authorization\PermissionCatalog;
use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Authorization\UserType;
use App\Licensing\LicenseSeats;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use Inertia\Testing\AssertableInertia;
use Modules\ServiceDesk\Domain\Robot;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\Work\Domain\Issue;

require_once __DIR__.'/desk.php';

/* S-1990: ready roles for the service desk, and accounts of customers that cost nothing. S-1970: staff and the portal. */

/** Places of the license in use, of both kinds. */
function deskSeats(): int
{
    return app(LicenseSeats::class)->used(UserType::Full) + app(LicenseSeats::class)->used(UserType::Light);
}

beforeEach(function () {
    $this->travelTo('2027-02-15 09:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
});

it('gives the service agent the queues and replies, not kinds, targets or mailboxes, and own roles nothing', function () {
    $own = Role::query()->create(['key' => 'own', 'name' => 'Own role', 'user_type' => 'full', 'requires_two_factor' => false]);
    deskOn();
    $can = fn (Role $role): array => collect($role->permissionKeys())->filter(fn (string $p): bool => str_starts_with($p, 'servicedesk.'))->sort()->values()->all();

    expect($can(Role::query()->where('key', 'service_agent')->sole()))->toBe(['servicedesk.agent', 'servicedesk.reply_public', 'servicedesk.view_queues'])
        ->and($can(Role::query()->where('key', 'customer')->sole()))->toBe(['servicedesk.portal.use'])
        ->and($can(Role::query()->where('key', 'employee')->sole()))->toBe([])
        ->and($can($own))->toBe([]);

    $selma = deskUser('service_agent', 'Selma Service');
    $this->actingAs($selma)->get('/service-desk')->assertOk();
    $this->get('/service-desk/settings')->assertForbidden();
    $this->get('/service-desk/settings/kinds')->assertForbidden();
    $this->actingAs(deskUser('employee', 'Tarik Team'))->get('/service-desk')->assertForbidden();
});

it('lets 25 contacts in with a license whose places are all used, and counts none of them', function () {
    deskOn(2);
    deskUser('employee', 'Emir Employee');
    $used = deskSeats();
    expect($used)->toBe(2);
    $company = deskCustomer('Demo d.o.o.');
    foreach (range(1, 25) as $n) {
        deskPerson(deskContact($company, "Lena{$n}"));
    }

    expect(User::query()->where('user_type', 'portal')->count())->toBe(25)
        ->and(deskSeats())->toBe($used);
});

it('refuses every other right for the role of customers, and the right of the portal for staff', function () {
    deskOn();
    $customer = Role::query()->where('key', 'customer')->sole();
    $rights = fn (Role $role, array $list) => $this->actingAs($this->amra)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->patch("/admin/roles/{$role->id}", ['give' => $list]);
    $rights($customer, ['projects.view'])->assertForbidden();

    expect(fn () => app(RoleManager::class)->grant($customer, ['projects.view']))->toThrow(InvalidRoleChange::class)
        ->and(fn () => app(RoleManager::class)->grant(Role::query()->where('key', 'employee')->sole(), ['servicedesk.portal.use']))->toThrow(InvalidRoleChange::class)
        ->and(fn () => app(RoleManager::class)->grantInProject(ProjectRole::query()->firstOrFail(), ['servicedesk.portal.use']))->toThrow(InvalidRoleChange::class)
        ->and($customer->permissionKeys())->toBe(['servicedesk.portal.use']);
});

it('makes tasks by an account that cannot sign in, is not counted and is offered to nobody', function () {
    deskOn();
    $used = deskSeats();
    $company = deskCustomer('Demo d.o.o.');
    [$project] = deskProject($company, 'Support Demo', $this->amra);
    deskPlace($company, $project->id);
    $request = deskAsk(deskPerson(deskContact($company, 'Lena')));
    $robot = app(Robot::class)->account();

    expect(Issue::query()->findOrFail($request->issue_id)->reporter_id)->toBe($robot->id)
        ->and($robot->user_type)->toBe(UserType::Service)
        ->and($robot->name)->toBe('Servisni centar')
        ->and($robot->deactivated_at)->not->toBeNull()
        ->and(deskSeats())->toBe($used);
    $this->actingAs($this->amra)->get("/tasks/{$request->issue_id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
        ->where('options.people', fn ($people): bool => ! str_contains((string) json_encode($people), $robot->id)));
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->get('/admin/users')->assertOk()->assertDontSee($robot->id);
});

it('shows Amra the portal of Lena for reading only, and keeps it in the audit log', function () {
    deskOn();
    $company = deskCustomer('Demo d.o.o.');
    $lena = deskPerson(deskContact($company, 'Lena'));
    deskAsk($lena, 'Printer in room 2');
    $this->actingAs($this->amra)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->post("/admin/users/{$lena->id}/preview")->assertRedirect('/portal');

    $this->get('/portal')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('ServiceDesk::portal/Home', false)->where('requests.0.subject', 'Printer in room 2'));
    $this->post('/portal/requests', ['subject' => 'Written by Amra', 'body' => 'x']);
    expect(ServiceRequest::query()->count())->toBe(1)
        ->and(AuditEntry::query()->where('action', 'like', '%preview%')->exists())->toBeTrue();
});

it('leads staff from the portal to the queues', function () {
    deskOn();
    $this->actingAs(deskUser('service_agent', 'Selma Service'))->get('/portal')->assertRedirect('/service-desk');
    $this->get('/portal/requests/1')->assertRedirect('/service-desk');
    // Who has no right of the service desk learns nothing of it.
    $this->actingAs(deskUser('employee', 'Tarik Team'))->get('/portal')->assertNotFound();
});

it('closes the portal and the queues while the module is off', function () {
    deskOn();
    $lena = deskPerson(deskContact(deskCustomer('Demo d.o.o.'), 'Lena'));
    app(TenantModules::class)->disable('servicedesk');
    app()->forgetScopedInstances();

    $this->actingAs($lena)->get('/portal')->assertNotFound();
    $this->actingAs($this->amra)->get('/service-desk')->assertNotFound();
});

it('names every right with words and what it needs', function () {
    deskOn();
    $catalog = app(PermissionCatalog::class);
    expect($catalog->info('servicedesk.reply_public')->needs)->toContain('servicedesk.view_queues')
        ->and(app(Permissions::class)->allows($this->amra, 'servicedesk.portal.invite'))->toBeTrue();
});
