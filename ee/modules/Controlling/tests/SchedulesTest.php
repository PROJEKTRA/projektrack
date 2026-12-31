<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Authorization\RoleManager;
use App\Backup\QueuedMails;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Notifications\NotificationPreferences;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Modules\Controlling\Domain\QueuedReports;
use Modules\Controlling\Domain\ReportDelivery;
use Modules\Controlling\Domain\ReportReady;
use Modules\Controlling\Domain\ReportSchedule;
use Modules\Controlling\Domain\ScheduleStopped;
use Modules\Controlling\Domain\SendReport;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\BusinessLicense;
use Tests\Support\WebsiteExample;

/*
 * S-1924: a report by mail holds what its receiver may see at that moment, comes at its time, and only once.
 */

beforeEach(function () {
    $this->tenant->update(['timezone' => 'Europe/Sarajevo']);
    $this->site = (new WebsiteExample($this->tenant))->worked();
    $this->amra = WebsiteExample::person('admin', 'Amra');
    $this->file = BusinessLicense::install();
    app(TenantModules::class)->enable('controlling');
    Notification::fake();
    config(['queue.default' => 'sync']);
    $this->travelTo(CarbonImmutable::parse('2027-04-01 10:00', 'Europe/Sarajevo'));
});

afterEach(fn () => @unlink($this->file));

/** @param array<string, mixed> $with */
function scSave(User $user, array $with, ?string $id = null): TestResponse
{
    WebsiteExample::fresh();

    return test()->actingAs($user)->json($id === null ? 'POST' : 'PUT', '/controlling/schedules'.($id === null ? '' : "/{$id}"), [
        'report' => 'hours_by_project', 'only_for' => null, 'period' => 'last_12_months', 'file_format' => 'xlsx', 'every' => 'week', 'weekday' => 1, 'monthday' => null, 'at_time' => '07:00', 'send_empty' => true, 'people' => [$user->id], ...$with,
    ]);
}

/** The clock of the company shows this, and the scheduler comes by. */
function scAt(string $time): void
{
    test()->travelTo(CarbonImmutable::parse($time, 'Europe/Sarajevo'));
    WebsiteExample::fresh();
    // Days have gone by: nobody is still signed in from before.
    test()->flushSession();
    test()->artisan('projektrack:controlling:reports')->assertSuccessful();
}

function scRole(User $user, string $role, bool $has): void
{
    WebsiteExample::fresh();
    app(RoleManager::class)->{$has ? 'assign' : 'revoke'}($user, Role::query()->where('key', $role)->firstOrFail());
}

function scMail(User $to): MailMessage
{
    return Notification::sent($to, ReportReady::class)->last()->toMail($to);
}

it('sends each one an own report on Monday at seven, made with the own rights', function () {
    scSave($this->amra, ['people' => [$this->amra->id, $this->site->selma->id, $this->site->lejla->id]])->assertRedirect();
    scAt('2027-04-05 06:59');
    Notification::assertNothingSent();
    // The right goes after the schedule was made, and before the mail.
    scRole($this->site->lejla, 'controller', false);
    scAt('2027-04-05 07:00');
    scAt('2027-04-05 07:01');

    Notification::assertSentToTimes($this->site->selma, ReportReady::class, 1);
    Notification::assertNotSentTo($this->site->lejla, ReportReady::class);
    $files = array_map(fn (User $u): array => scMail($u)->rawAttachments, [$this->amra, $this->site->selma]);
    $path = tempnam(sys_get_temp_dir(), 'pt').'.xlsx';
    file_put_contents($path, $files[1][0]['data']);
    expect($files[1][0]['name'])->toEndWith('.xlsx')->and(json_encode(IOFactory::load($path)->getActiveSheet()->toArray()))->toContain('Selma');
    unlink($path);
    // Who made it is told how many get nothing, and nobody is told more.
    WebsiteExample::fresh();
    $this->actingAs($this->amra)->get('/controlling/schedules')->assertInertia(fn (AssertableInertia $p) => $p->where('schedules.0.left_out', 1)->where('schedules.0.last.sent', 2)->where('schedules.0.last.failed', 0)->missing('schedules.0.last.left_out'));
    expect(is_subclass_of(SendReport::class, ShouldBeEncrypted::class))->toBeTrue();
});

it('puts no margin, no person and no amount into a mail, only the way to it', function (string $report) {
    scSave($this->amra, ['report' => $report])->assertRedirect();
    scAt('2027-04-05 07:00');
    $mail = scMail($this->amra);
    expect($mail->rawAttachments)->toBe([])->and($mail->actionUrl)->toContain("/controlling/reports?report={$report}")
        ->and((string) $mail->render())->not->toMatch('/BAM|\d+[.,]\d{2} ?%|Emir/');
})->with(['margin_by_customer', 'utilization_by_month']);

it('keeps its time when the clock changes, and goes out once', function (string $before, int $weekday, string $time, array $moments, int $mails) {
    $this->travelTo(CarbonImmutable::parse($before, 'Europe/Sarajevo'));
    scSave($this->amra, ['weekday' => $weekday, 'at_time' => $time])->assertRedirect();
    foreach ($moments as $moment) {
        $this->travelTo(CarbonImmutable::parse($moment, 'UTC'));
        $this->artisan('projektrack:controlling:reports')->assertSuccessful();
    }
    Notification::assertSentToTimes($this->amra, ReportReady::class, $mails);
})->with([
    'summer begins, 02:30 is not there' => ['2027-03-26 10:00', 7, '02:30', ['2027-03-28 00:59', '2027-03-28 01:30', '2027-03-28 02:30'], 1],
    'winter begins, 02:30 is there twice' => ['2026-10-23 10:00', 7, '02:30', ['2026-10-25 00:30', '2026-10-25 01:30'], 1],
    'Monday after the change is seven o clock, not six' => ['2026-10-23 10:00', 1, '07:00', ['2026-10-26 05:59'], 0],
]);

it('makes up for a time the server slept through with one mail for the day it was meant for', function () {
    scSave($this->amra, ['period' => 'last_week'])->assertRedirect();
    scAt('2027-04-13 09:00');
    Notification::assertSentToTimes($this->amra, ReportReady::class, 1);
    expect(Notification::sent($this->amra, ReportReady::class)->last()->arguments())->toMatchArray(['from' => '2027-04-05', 'to' => '2027-04-11'])
        ->and(ReportSchedule::query()->sole()->next_at?->toIso8601ZuluString())->toBe('2027-04-19T05:00:00Z');
});

it('knows the third working day of a month, holidays not counted', function () {
    // 1.5.2027 is a Saturday: Monday the 3rd, Tuesday the 4th, Wednesday the 5th.
    $this->travelTo(CarbonImmutable::parse('2027-04-20 10:00', 'Europe/Sarajevo'));
    scSave($this->amra, ['every' => 'workday3', 'weekday' => null])->assertRedirect();
    expect(ReportSchedule::query()->sole()->next_at?->toIso8601ZuluString())->toBe('2027-05-05T05:00:00Z');
});

it('says in one line that nothing is there, or nothing at all if that is wished', function () {
    foreach ([true, false] as $wished) {
        scSave($this->amra, ['period' => 'this_week', 'send_empty' => $wished])->assertRedirect();
    }
    scAt('2027-04-05 07:00');
    Notification::assertSentToTimes($this->amra, ReportReady::class, 1);
    expect(scMail($this->amra)->rawAttachments)->toBe([])->and(ReportDelivery::query()->pluck('status')->sort()->values()->all())->toBe(['empty', 'sent']);
});

it('goes to others only with the right to share, asked again when it is sent, and never outside the company', function () {
    scSave($this->site->selma, [])->assertRedirect();
    scSave($this->site->selma, ['people' => [$this->amra->id]])->assertJsonValidationErrors('people');
    $stranger = app(TenantContext::class)->run(Tenant::factory()->create(), fn (): User => User::factory()->create());
    scSave($this->amra, ['people' => [$stranger->id]])->assertJsonValidationErrors('people');
    scSave($this->amra, ['people' => ['somebody@example.org']])->assertUnprocessable();

    // Lejla loses the right to share, not the right to look.
    scSave($this->site->lejla, ['people' => [$this->site->lejla->id, $this->amra->id]])->assertRedirect();
    scRole($this->site->lejla, 'project_lead', true);
    scRole($this->site->lejla, 'controller', false);
    ReportSchedule::query()->where('owner_id', $this->site->selma->id)->delete();
    scAt('2027-04-05 07:00');
    Notification::assertNotSentTo($this->amra, ReportReady::class);
});

it('stops when its owner has left, tells who manages the settings once, and goes on when it is taken over', function () {
    scSave($this->site->lejla, ['people' => [$this->site->selma->id]])->assertRedirect();
    $this->site->lejla->forceFill(['deactivated_at' => now()])->save();
    scAt('2027-04-05 07:00');
    scAt('2027-04-12 07:00');
    Notification::assertNotSentTo($this->site->selma, ReportReady::class);
    Notification::assertSentToTimes($this->amra, ScheduleStopped::class, 1);

    $id = ReportSchedule::query()->sole()->id;
    WebsiteExample::fresh();
    $this->actingAs($this->site->selma)->postJson("/controlling/schedules/{$id}/take-over")->assertForbidden();
    $this->actingAs($this->amra)->postJson("/controlling/schedules/{$id}/take-over")->assertRedirect();
    scAt('2027-04-19 07:00');
    Notification::assertSentToTimes($this->site->selma, ReportReady::class, 1);
});

it('keeps schedules to their owner, also through the interface, and sends none without a license or after a restore', function () {
    WebsiteExample::api($this->amra, ['controlling:read', 'controlling:write', 'projects:read', 'core:admin']);
    $input = ['report' => 'hours_by_project', 'period' => 'last_week', 'file_format' => 'pdf', 'every' => 'week', 'weekday' => 1, 'at_time' => '07:00', 'send_empty' => true, 'people' => [$this->amra->id]];
    $id = $this->postJson('/api/v1/controlling/schedules', $input)->assertCreated()->json('id');
    $this->getJson('/api/v1/controlling/schedules')->assertOk()->assertJsonPath('data.0.id', $id);
    WebsiteExample::api($this->site->selma, ['controlling:read', 'controlling:write', 'projects:read']);
    $this->getJson('/api/v1/controlling/schedules')->assertOk()->assertJsonPath('data', []);
    $this->putJson("/api/v1/controlling/schedules/{$id}", [...$input, 'people' => [$this->site->selma->id]])->assertNotFound();
    $this->deleteJson("/api/v1/controlling/schedules/{$id}")->assertNotFound();

    // A mail that waited in a backup, and a time that is over since.
    ReportDelivery::query()->create(['schedule_id' => $id, 'user_id' => $this->amra->id, 'due_at' => now()->subDay(), 'status' => 'queued']);
    $this->travelTo(CarbonImmutable::parse('2027-04-06 10:00', 'Europe/Sarajevo'));
    expect(collect(app()->tagged(QueuedMails::TAG))->first(fn ($q): bool => $q instanceof QueuedReports)->failAfterRestore())->toBe(1);
    scAt('2027-04-06 10:01');
    BusinessLicense::gone();
    scAt('2027-04-12 07:00');
    Notification::assertNothingSent();
});

it('sends the way to a report and no file to an address nobody has confirmed', function () {
    scSave($this->amra, ['report' => 'income_by_month', 'people' => [$this->site->lejla->id]])->assertRedirect();
    $this->site->lejla->forceFill(['email_verified_at' => null])->save();
    scAt('2027-04-05 07:00');
    $mail = scMail($this->site->lejla);
    expect($mail->rawAttachments)->toBe([])->and($mail->actionUrl)->toContain('/controlling/reports?report=income_by_month')
        ->and(AuditEntry::query()->where('action', 'controlling.report_mailed')->sole()->contextData()['file'])->toBeNull();
});

it('writes no mail down for who has switched them off', function () {
    scSave($this->amra, [])->assertRedirect();
    app(NotificationPreferences::class)->save($this->amra, ['controlling.report' => false]);
    scAt('2027-04-05 07:00');
    Notification::assertSentToTimes($this->amra, ReportReady::class, 1);
    expect(Notification::sent($this->amra, ReportReady::class)->last()->message())->toBe('controlling:schedule.mail_link')
        ->and(AuditEntry::query()->where('action', 'controlling.report_mailed')->exists())->toBeFalse();
    // The list calls it what it was: a notice in the program and no mail.
    WebsiteExample::fresh();
    $this->actingAs($this->amra)->get('/controlling/schedules')->assertInertia(fn (AssertableInertia $p) => $p->where('schedules.0.last.sent', 0)->where('schedules.0.last.in_app', 1)->where('schedules.0.last.failed', 0));
});

it('sends nothing to others for an owner who lost a right to it', function (string $right) {
    scSave($this->site->lejla, ['people' => [$this->amra->id]])->assertRedirect();
    app(RoleManager::class)->revokePermissions($this->site->lejla->roles()->firstOrFail(), [$right]);
    scAt('2027-04-05 07:00');
    Notification::assertNotSentTo($this->amra, ReportReady::class);
})->with(['controlling.view', 'controlling.share']);

it('leaves the schedule of who has left to those who can open the page, over the API with the scope of settings', function () {
    scSave($this->site->lejla, ['people' => [$this->site->selma->id]])->assertRedirect();
    $id = ReportSchedule::query()->sole()->id;
    app(RoleManager::class)->grant($this->site->emir->roles()->firstOrFail(), ['core.settings.manage']);
    $this->site->lejla->forceFill(['deactivated_at' => now()])->save();
    scAt('2027-04-05 07:00');
    Notification::assertSentToTimes($this->amra, ScheduleStopped::class, 1);
    Notification::assertNotSentTo($this->site->emir, ScheduleStopped::class);
    $this->actingAs($this->site->emir)->postJson("/controlling/schedules/{$id}/take-over")->assertForbidden();

    WebsiteExample::api($this->amra, ['controlling:write']);
    $this->deleteJson("/api/v1/controlling/schedules/{$id}")->assertNotFound();
    WebsiteExample::api($this->amra, ['controlling:write', 'core:admin']);
    $this->deleteJson("/api/v1/controlling/schedules/{$id}")->assertNoContent();
});

it('can be removed without a license', function () {
    scSave($this->amra, [])->assertRedirect();
    BusinessLicense::gone();
    WebsiteExample::fresh();
    $this->actingAs($this->amra)->deleteJson('/controlling/schedules/'.ReportSchedule::query()->sole()->id)->assertRedirect();
    expect(ReportSchedule::query()->exists())->toBeFalse();
});
