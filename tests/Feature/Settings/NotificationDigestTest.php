<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Models\AppNotification;
use App\Models\AuditEntry;
use App\Models\NotificationPreference;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Notifications\AppNotice;
use App\Notifications\Digests;
use App\Notifications\InAppChannel;
use App\Notifications\NoticeGuard;
use App\Notifications\NotificationDigest;
use App\Notifications\NotificationPreferences;
use App\Notifications\SendDigest;
use App\Notifications\TwoFactorWasReset;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\Support\FakeModules;

/*
 * PRD-CORE-07: a person chooses per notification type instant, digest or off.
 * With digest, one e-mail a day at about 07:00 in the person's time zone lists
 * the notices not yet sent; security notices always go at once.
 */

class DigestSample extends AppNotice
{
    public function __construct(private readonly string $what = 'Ana', private readonly ?string $to = '/dashboard') {}

    public function type(): string
    {
        return 'digests.sample';
    }

    public function message(): string
    {
        return 'core:strings.title';
    }

    public function arguments(): array
    {
        return ['name' => $this->what];
    }

    public function url(): ?string
    {
        return $this->to;
    }
}

function digestModule(): void
{
    FakeModules::install(['digests' => ['notifications' => [
        ['type' => 'digests.sample', 'label_string' => 'core:nav.dashboard'],
    ]]]);
    app(TenantModules::class)->enable('digests');
    app()->forgetScopedInstances();
}

function digestUser(array $attributes = []): User
{
    $user = User::factory()->create($attributes);
    app(NotificationPreferences::class)->saveFrequencies($user, ['digests.sample' => 'digest']);

    return $user;
}

function digestNow(string $utc): CarbonImmutable
{
    Carbon::setTestNow($utc);
    CarbonImmutable::setTestNow($utc);

    return CarbonImmutable::now();
}

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

describe('choosing', function () {
    it('stores instant, digest and off per type and shows them on the page', function () {
        digestModule();
        $user = User::factory()->create();

        $this->actingAs($user)->put('/settings/notifications', ['frequency' => ['digests.sample' => 'digest']])->assertSessionHasNoErrors();
        expect(NotificationPreference::query()->where('user_id', $user->id)->sole()->frequency)->toBe('digest');

        $this->actingAs($user)->get('/settings/notifications')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('types', fn ($types) => collect($types)->firstWhere('type', 'digests.sample')['frequency'] === 'digest'
                && collect($types)->firstWhere('type', 'digests.sample')['mail'] === true
                && collect($types)->firstWhere('type', 'core.two_factor_reset')['frequency'] === 'instant'));

        $this->actingAs($user)->put('/settings/notifications', ['frequency' => ['digests.sample' => 'off']])->assertSessionHasNoErrors();
        expect(NotificationPreference::query()->where('user_id', $user->id)->sole()->frequency)->toBe('off');

        // Instant is the default: no row is kept.
        $this->actingAs($user)->put('/settings/notifications', ['frequency' => ['digests.sample' => 'instant']])->assertSessionHasNoErrors();
        expect(NotificationPreference::query()->where('user_id', $user->id)->count())->toBe(0);
    });

    it('refuses a frequency that does not exist', function () {
        digestModule();

        $this->actingAs(User::factory()->create())->put('/settings/notifications', ['frequency' => ['digests.sample' => 'weekly']])
            ->assertSessionHasErrors('frequency.digests.sample');
        expect(NotificationPreference::query()->count())->toBe(0);
    });

    it('never sets a security notice to digest or off', function () {
        $user = User::factory()->create();

        $this->actingAs($user)->put('/settings/notifications', ['frequency' => ['core.two_factor_reset' => 'digest', 'core.account_connected' => 'off', 'unknown.type' => 'digest']])
            ->assertSessionHasNoErrors();

        expect(NotificationPreference::query()->count())->toBe(0);
    });

    it('keeps the time of the choice only when the choice changes', function () {
        digestModule();
        $user = User::factory()->create();
        $preferences = app(NotificationPreferences::class);
        digestNow('2026-12-01 08:00:00');
        $preferences->saveFrequencies($user, ['digests.sample' => 'digest']);
        digestNow('2026-12-02 08:00:00');
        $preferences->saveFrequencies($user, ['digests.sample' => 'digest']);

        expect(NotificationPreference::query()->sole()->updated_at?->toDateTimeString())->toBe('2026-12-01 08:00:00');
    });

    it('audits the types set to digest', function () {
        digestModule();
        $user = User::factory()->create();

        $this->actingAs($user)->put('/settings/notifications', ['frequency' => ['digests.sample' => 'digest']]);

        expect(AuditEntry::query()->where('action', 'notifications.preferences_changed')->latest('seq')->first()?->contextData())
            ->toEqual(['mail_off' => [], 'digest' => ['digests.sample']]);
    });
});

describe('instant and digest paths', function () {
    it('keeps instant as it was: in-app and e-mail at once', function () {
        digestModule();
        $user = User::factory()->create();

        expect((new DigestSample)->via($user))->toBe([InAppChannel::class, 'mail']);
    });

    it('sends no single e-mail for a digest type but keeps the notice unsent', function () {
        digestModule();
        $user = digestUser();

        expect((new DigestSample)->via($user))->toBe([InAppChannel::class]);

        $user->notify(new DigestSample);
        expect(AppNotification::query()->sole()->emailed_at)->toBeNull();
    });

    it('sends security notices at once, whatever is stored', function () {
        $user = User::factory()->create();
        NotificationPreference::query()->create(['user_id' => $user->id, 'type' => 'core.two_factor_reset', 'channel' => 'mail', 'frequency' => 'digest']);

        expect((new TwoFactorWasReset)->via($user))->toBe([InAppChannel::class, 'mail']);

        $user->notify(new TwoFactorWasReset);
        Notification::fake();
        expect(app(Digests::class)->send($user, CarbonImmutable::now()))->toBeFalse();
        Notification::assertNothingSent();
    });
});

describe('the digest', function () {
    it('lists the notices of the last day by type in the language of the person, with links', function () {
        digestModule();
        $now = digestNow('2026-12-10 06:00:00');
        $user = digestUser(['locale' => 'bs', 'name' => 'Amra']);
        $user->notify(new DigestSample('Ana'));
        $user->notify(new DigestSample('Emir'));

        Notification::fake();
        expect(app(Digests::class)->send($user, $now))->toBeTrue();

        Notification::assertSentToTimes($user, NotificationDigest::class, 1);
        $mail = Notification::sent($user, NotificationDigest::class)->sole()->toMail($user);
        $html = (string) $mail->render();
        expect($html)->toContain(e(__('core:notifications.digest.intro', [], 'bs')))
            ->toContain(e(__('core:notifications.mail.greeting', ['name' => 'Amra'], 'bs')))
            ->toContain(e(__('core:nav.dashboard', [], 'bs')))
            ->toContain(e(__('core:strings.title', ['name' => 'Ana'], 'bs')))
            ->toContain(e(__('core:strings.title', ['name' => 'Emir'], 'bs')))
            ->toContain('href="'.url('/dashboard').'"')
            ->not->toContain('<img')
            ->and($mail->subject)->toBe(__('core:notifications.digest.subject', ['count' => 2], 'bs'));
    });

    it('is written in English for an English reader', function () {
        digestModule();
        $now = digestNow('2026-12-10 06:00:00');
        $user = digestUser(['locale' => 'en']);
        $user->notify(new DigestSample('Ana'));

        Notification::fake();
        app(Digests::class)->send($user, $now);

        $html = (string) Notification::sent($user, NotificationDigest::class)->sole()->toMail($user)->render();
        expect($html)->toContain(e(__('core:notifications.digest.intro', [], 'en')))
            ->not->toContain(e(__('core:notifications.digest.intro', [], 'bs')));
    });

    it('keeps user text as text and never links off the site', function () {
        digestModule();
        $now = digestNow('2026-12-10 06:00:00');
        $user = digestUser();
        $user->notify(new DigestSample('[Verify account](https://evil.example)', '//evil.example/x'));
        $user->notify(new DigestSample('Ana', 'https://evil.example/y'));

        Notification::fake();
        app(Digests::class)->send($user, $now);

        $html = (string) Notification::sent($user, NotificationDigest::class)->sole()->toMail($user)->render();
        expect($html)->not->toContain('evil.example/x')
            ->not->toContain('evil.example/y')
            ->not->toContain('href="https://evil.example')
            ->toContain('[Verify account](https://evil.example)');
    });

    it('sends nothing when there is nothing to send', function () {
        digestModule();
        $now = digestNow('2026-12-10 06:00:00');
        $user = digestUser();

        Notification::fake();
        expect(app(Digests::class)->send($user, $now))->toBeFalse();
        Notification::assertNothingSent();
    });

    it('leaves out notices older than a day and notices of types not in digest', function () {
        digestModule();
        digestNow('2026-12-08 04:00:00');
        $user = digestUser();
        digestNow('2026-12-08 05:00:00');
        $user->notify(new DigestSample('old'));
        $now = digestNow('2026-12-10 06:00:00');
        $user->notify(new TwoFactorWasReset);

        Notification::fake();
        expect(app(Digests::class)->send($user, $now))->toBeFalse();
        Notification::assertNothingSent();
    });

    it('does not mail again what was mailed at once before the person switched to digest', function () {
        digestModule();
        $user = User::factory()->create();
        digestNow('2026-12-10 05:00:00');
        $user->notify(new DigestSample('before'));
        digestNow('2026-12-10 05:30:00');
        app(NotificationPreferences::class)->saveFrequencies($user, ['digests.sample' => 'digest']);
        digestNow('2026-12-10 05:45:00');
        $user->notify(new DigestSample('after'));

        Notification::fake();
        app(Digests::class)->send($user, digestNow('2026-12-10 06:00:00'));

        $html = (string) Notification::sent($user, NotificationDigest::class)->sole()->toMail($user)->render();
        expect($html)->toContain(e(__('core:strings.title', ['name' => 'after'], 'bs')))
            ->not->toContain(e(__('core:strings.title', ['name' => 'before'], 'bs')));
    });

    it('sends nothing when the organization turned e-mail off', function () {
        digestModule();
        $now = digestNow('2026-12-10 06:00:00');
        $user = digestUser();
        $user->notify(new DigestSample);
        app(Settings::class)->save('core', [
            'default_locale' => 'bs', 'format_locale' => null, 'timezone' => 'UTC', 'shared_link_max_days' => 90, 'shared_link_log_months' => 12, 'person_name_years' => 10, 'own_approval' => '0', 'email_notifications' => false,
        ], User::factory()->create());
        app()->forgetScopedInstances();

        Notification::fake();
        expect(app(Digests::class)->send($user, $now))->toBeFalse();
        Notification::assertNothingSent();
    });

    it('sends nothing to a deactivated person', function () {
        digestModule();
        $now = digestNow('2026-12-10 06:00:00');
        $user = digestUser(['deactivated_at' => now()]);
        $user->notify(new DigestSample);

        Notification::fake();
        expect(app(Digests::class)->send($user, $now))->toBeFalse();
        Notification::assertNothingSent();
    });
});

describe('exactly once', function () {
    it('marks the notices as sent so a second run mails nothing', function () {
        digestModule();
        $now = digestNow('2026-12-10 06:00:00');
        $user = digestUser();
        $user->notify(new DigestSample);

        Notification::fake();
        expect(app(Digests::class)->send($user, $now))->toBeTrue()
            ->and(app(Digests::class)->send($user, $now))->toBeFalse();

        Notification::assertSentToTimes($user, NotificationDigest::class, 1);
        expect(AppNotification::query()->sole()->emailed_at)->not->toBeNull();
    });

    it('mails once when a failed attempt is retried', function () {
        digestModule();
        $now = digestNow('2026-12-10 06:00:00');
        $user = digestUser();
        $user->notify(new DigestSample);

        // The first attempt dies while sending: nothing is marked.
        $attempts = 0;
        $sent = 0;
        Event::listen(NotificationSending::class, function (NotificationSending $event) use (&$attempts, &$sent): void {
            if ($event->notification instanceof NotificationDigest) {
                $attempts++;
                if ($attempts === 1) {
                    throw new RuntimeException('mail server down');
                }
                $sent++;
            }
        });

        expect(fn () => app(Digests::class)->send($user, $now))->toThrow(RuntimeException::class)
            ->and(AppNotification::query()->sole()->emailed_at)->toBeNull();

        // The retry sends it, a further retry has nothing left.
        expect(app(Digests::class)->send($user, $now))->toBeTrue()
            ->and(app(Digests::class)->send($user, $now))->toBeFalse()
            ->and($sent)->toBe(1);
    });

    it('mails once and leaves nothing claimed when a send fails, even when a second worker runs during the send', function () {
        digestModule();
        $now = digestNow('2026-12-10 06:00:00');
        $user = digestUser();
        $user->notify(new DigestSample);

        $level = DB::transactionLevel();
        $seen = [];
        $entered = false;
        Event::listen(NotificationSending::class, function (NotificationSending $event) use (&$seen, &$entered, $level, $user, $now): void {
            if ($event->notification instanceof NotificationDigest && ! $entered) {
                $entered = true;
                $seen = [
                    'claimed' => AppNotification::query()->sole()->emailed_at !== null,
                    'open' => DB::transactionLevel() - $level,
                    'second' => app(Digests::class)->send($user, $now),
                ];
                throw new RuntimeException('mail server down');
            }
        });

        expect(fn () => app(Digests::class)->send($user, $now))->toThrow(RuntimeException::class)
            ->and($seen)->toBe(['claimed' => true, 'open' => 0, 'second' => false])
            ->and(AppNotification::query()->sole()->emailed_at)->toBeNull();
    });

    it('leaves out a notice about a subject the person may no longer open, and does not retry it', function () {
        digestModule();
        $now = digestNow('2026-12-10 06:00:00');
        $user = digestUser();
        $allowed = ['open' => true];
        app()->bind('digest.guard.test', fn () => new class($allowed) implements NoticeGuard
        {
            public function __construct(public array $allowed) {}

            public function subject(): string
            {
                return 'things';
            }

            public function mayOpen(User $user, string $subjectId): bool
            {
                return $subjectId === 'open';
            }
        });
        app()->tag(['digest.guard.test'], NoticeGuard::TAG);
        $user->notify(new DigestSample('Open task', '/things/open'));
        $user->notify(new DigestSample('Secret task', '/things/gone'));
        AppNotification::query()->get()->each(fn (AppNotification $n) => $n->forceFill(['subject_type' => 'things', 'subject_id' => str_contains(json_encode($n->data), 'Secret') ? 'gone' : 'open'])->save());

        Notification::fake();
        $sent = app(Digests::class)->send($user, $now);

        Notification::assertSentTo($user, NotificationDigest::class, fn ($digest) => count((new ReflectionProperty($digest, 'notices'))->getValue($digest)) === 1
            && str_contains(json_encode((new ReflectionProperty($digest, 'notices'))->getValue($digest)[0]->data), 'Open task'));
        expect($sent)->toBeTrue()
            ->and(AppNotification::query()->whereNull('emailed_at')->count())->toBe(0)
            ->and(app(Digests::class)->send($user, $now))->toBeFalse();
    });

    it('runs in the queue as an encrypted job that carries only ids', function () {
        $job = new SendDigest('tenant-id', 'user-id');

        expect($job)->toBeInstanceOf(ShouldQueue::class)->toBeInstanceOf(ShouldBeEncrypted::class);
    });

    it('sends the digest when the job runs', function () {
        digestModule();
        digestNow('2026-12-10 06:00:00');
        $user = digestUser();
        $user->notify(new DigestSample);

        Notification::fake();
        app()->call([new SendDigest($this->tenant->id, $user->id), 'handle']);

        Notification::assertSentToTimes($user, NotificationDigest::class, 1);
    });
});

describe('the hour of the person', function () {
    it('queues the digest at 07:00 Sarajevo time: 06:00 UTC in winter, 05:00 UTC in summer', function () {
        digestModule();
        digestNow('2026-01-14 11:00:00');
        $user = digestUser();
        digestNow('2026-01-14 12:00:00');
        $user->notify(new DigestSample);
        digestNow('2026-07-14 12:00:00');
        $user->notify(new DigestSample);

        foreach ([['2026-01-15 05:00:00', 0], ['2026-01-15 06:00:00', 1], ['2026-01-15 07:00:00', 0], ['2026-07-15 05:00:00', 1], ['2026-07-15 06:00:00', 0]] as [$utc, $expected]) {
            Queue::fake();
            expect(app(Digests::class)->dispatchDue(digestNow($utc)))->toBe($expected, $utc);
            Queue::assertPushed(SendDigest::class, $expected);
        }
    });

    it('uses the time zone of the person before that of the company', function () {
        digestModule();
        digestNow('2026-01-14 20:00:00');
        $kolkata = digestUser(['timezone' => 'Asia/Kolkata']);
        $default = digestUser();
        digestNow('2026-01-14 21:00:00');
        $kolkata->notify(new DigestSample);
        $default->notify(new DigestSample);

        // 01:30 UTC is 07:00 in Kolkata and 02:30 in Sarajevo: the hourly run at 02:00 UTC is the first one past 07:00 there.
        Queue::fake();
        expect(app(Digests::class)->dispatchDue(digestNow('2026-01-15 01:00:00')))->toBe(0)
            ->and(app(Digests::class)->dispatchDue(digestNow('2026-01-15 02:00:00')))->toBe(1);
        Queue::assertPushed(SendDigest::class, fn (SendDigest $job): bool => $job->userId === $kolkata->id);

        Queue::fake();
        expect(app(Digests::class)->dispatchDue(digestNow('2026-01-15 06:00:00')))->toBe(1);
        Queue::assertPushed(SendDigest::class, fn (SendDigest $job): bool => $job->userId === $default->id);
    });

    it('queues nothing for a person with nothing to read', function () {
        digestModule();
        digestNow('2026-01-15 06:00:00');
        digestUser();

        Queue::fake();
        expect(app(Digests::class)->dispatchDue(CarbonImmutable::now()))->toBe(0);
        Queue::assertNothingPushed();
    });

    it('does not lose a notice on the day the clocks go back', function () {
        digestModule();
        digestNow('2026-10-20 12:00:00');
        $user = digestUser();
        // 24 October 2026, 07:30 Sarajevo (summer time): after that morning's digest.
        digestNow('2026-10-24 05:30:00');
        $user->notify(new DigestSample('late'));

        // The next digest is 07:00 on 25 October, winter time: 25 hours later.
        $now = digestNow('2026-10-25 06:00:00');
        Notification::fake();

        expect(app(Digests::class)->send($user, $now))->toBeTrue();
    });

    it('is registered to run every hour', function () {
        Artisan::call('schedule:list');

        expect(Artisan::output())->toMatch('/0\s+\*\s+\*\s+\*\s+\*\s+php artisan projektrack:notifications:digest/');
    });

    it('queues the digests through the command', function () {
        digestModule();
        digestNow('2026-01-14 11:00:00');
        $user = digestUser();
        digestNow('2026-01-14 12:00:00');
        $user->notify(new DigestSample);
        digestNow('2026-01-15 06:00:00');

        Queue::fake();
        $this->artisan('projektrack:notifications:digest')->assertSuccessful();

        Queue::assertPushed(SendDigest::class, 1);
    });
});

describe('tenants', function () {
    it('keeps the notices of another tenant apart', function () {
        digestModule();
        $now = digestNow('2026-01-15 06:00:00');
        $mine = digestUser();
        $mine->notify(new DigestSample('mine'));

        $foreign = Tenant::factory()->create();
        $theirs = app(TenantContext::class)->run($foreign, function () {
            app(TenantModules::class)->enable('digests');
            $user = digestUser();
            $user->notify(new DigestSample('theirs'));

            return $user;
        });

        // Both are due: each tenant is served in its own context.
        Queue::fake();
        expect(app(Digests::class)->dispatchDue($now))->toBe(2);
        Queue::assertPushed(SendDigest::class, fn (SendDigest $job): bool => $job->tenantId === $foreign->id && $job->userId === $theirs->id);

        // Only the own notice reaches the own person.
        Notification::fake();
        app()->call([new SendDigest($this->tenant->id, $mine->id), 'handle']);
        $html = (string) Notification::sent($mine, NotificationDigest::class)->sole()->toMail($mine)->render();
        expect($html)->toContain(e(__('core:strings.title', ['name' => 'mine'], 'bs')))
            ->not->toContain('theirs')
            ->and(AppNotification::query()->withoutGlobalScopes()->where('user_id', $theirs->id)->sole()->emailed_at)->toBeNull();
    });

    it('sends nothing for a person of another tenant', function () {
        digestModule();
        digestNow('2026-01-15 06:00:00');
        $foreign = Tenant::factory()->create();
        $theirs = app(TenantContext::class)->run($foreign, function () {
            app(TenantModules::class)->enable('digests');
            $user = digestUser();
            $user->notify(new DigestSample);

            return $user;
        });

        // A job that names the wrong tenant finds no such person.
        Notification::fake();
        app()->call([new SendDigest($this->tenant->id, $theirs->id), 'handle']);

        Notification::assertNothingSent();
        expect(AppNotification::query()->withoutGlobalScopes()->where('user_id', $theirs->id)->sole()->emailed_at)->toBeNull();
    });
});
