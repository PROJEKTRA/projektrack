<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Backup\BackupFile;
use App\Backup\BackupKeys;
use App\Doctor\DoctorAccess;
use App\Models\AuditEntry;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\UpdateFailed;
use App\Notifications\UpdateTakenBack;
use App\Tenancy\TenantContext;
use App\Update\Place;
use App\Update\ReleaseCheck;
use App\Update\Snapshot;
use App\Update\UpdateFindings;
use App\Update\Updates;
use App\Update\VersionList;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Tests\Support\SmallSite;

require_once __DIR__.'/helpers.php';

/* S-1878 to S-1880: what the page and the commands do around the process that exchanges the files (RunTest). */

beforeEach(function () {
    asideFromPostgresql();
    $this->site = SmallSite::make($this->app);
    config(['backup.public_key' => BackupFile::generateKeys()['public']]);
    Http::fake(['*' => Http::response('<html></html>')]);
    $this->operator = updateOperator();
    $this->site->release('0.31.1', ['config/new.php' => '<?php']);
    app(ReleaseCheck::class)->run(PHP_VERSION);
});

afterEach(fn () => $this->site->remove());

function askForUpdate(User $by, string $to = '0.31.1')
{
    return test()->actingAs($by)->withSession(['auth.password_confirmed_at' => time()])->post('/admin/updates/start', ['to' => $to]);
}

/** As the process leaves it behind when all went well. */
function finished(SmallSite $site, User $by): string
{
    app(Updates::class)->request($by, '0.31.1');
    $id = $site->state()['id'];
    mkdir($site->path('storage/update/old'));
    $site->write("storage/snapshots/{$id}.ptkbak", 'x');
    $site->write("storage/snapshots/{$id}.key", 'x');
    $site->state(['phase' => 'done', 'started' => time() - 200, 'closed' => time() - 120, 'opened' => time(), 'finished' => time()]);
    unlink($site->path('storage/update/due'));

    return $id;
}

it('S-1879 starts within a minute after a fresh password, for the operator only', function () {
    // Without a password first: nothing is asked for.
    $this->actingAs($this->operator)->post('/admin/updates/start', ['to' => '0.31.1'])->assertRedirect();
    expect(Updates::active(app(Place::class)))->toBeFalse();

    askForUpdate($this->operator)->assertRedirect();
    $state = $this->site->state();
    expect($state)->toMatchArray(['from' => '0.31.0', 'to' => '0.31.1', 'phase' => 'requested', 'by' => $this->operator->id])
        ->and(is_file($this->site->path('storage/update/due')))->toBeTrue()
        ->and($this->site->read('storage/update/run.php'))->toBe(file_get_contents(app_path('Update/run.php')))
        ->and(AuditEntry::query()->where('action', 'update.started')->sole()->contextData())->toEqual(['from' => '0.31.0', 'to' => '0.31.1']);
    if (PHP_OS_FAMILY !== 'Windows') {
        expect(fileperms($this->site->path('storage/update')) & 0777)->toBe(0700)->and(fileperms($this->site->path('storage/update/state.json')) & 0777)->toBe(0600);
    }
    $this->get('/admin/updates')->assertInertia(fn (AssertableInertia $page) => $page->where('run.phase', 'requested')->where('run.to', '0.31.1'));
    $this->get('/admin/updates/progress')->assertOk()->assertExactJson(['run' => ['phase' => 'requested', 'step' => null, 'from' => '0.31.0', 'to' => '0.31.1']]);

    // Two at once: the second is refused, and so is a check that would let it start.
    $id = $state['id'];
    askForUpdate($this->operator)->assertRedirect();
    expect($this->site->state()['id'])->toBe($id)->and(array_column(app(ReleaseCheck::class)->run(PHP_VERSION)['problems'], 'key'))->toContain('running');
});

it('S-1879 answers 404 to every other company, and has no API', function () {
    config(['doctor.operator_tenant' => Tenant::factory()->create()->slug]);
    app()->forgetInstance(DoctorAccess::class);
    $this->actingAs($this->operator)->withSession(['auth.password_confirmed_at' => time()]);
    $this->get('/admin/updates')->assertNotFound();
    $this->get('/admin/updates/progress')->assertNotFound();
    foreach (['start', 'check', 'key', 'confirm', 'look'] as $what) {
        // Not even the question for the password says that there is such a page.
        $this->withSession(['auth.password_confirmed_at' => 0])->post("/admin/updates/{$what}", ['to' => '0.31.1'])->assertNotFound();
        $this->withSession(['auth.password_confirmed_at' => time()])->post("/admin/updates/{$what}", ['to' => '0.31.1'])->assertNotFound();
    }
    expect(is_file($this->site->path('storage/update/state.json')))->toBeFalse()
        ->and(collect(Route::getRoutes()->getRoutes())->filter(fn ($route): bool => str_starts_with($route->uri(), 'api/') && str_contains($route->uri(), 'update'))->all())->toBe([]);
});

it('S-1879 starts nothing that was not checked, or has a problem', function (Closure $change) {
    $change($this->site);
    askForUpdate($this->operator)->assertRedirect();
    expect(is_file($this->site->path('storage/update/state.json')))->toBeFalse();
})->with([
    'another file since' => [fn (SmallSite $s) => $s->release('0.31.2')],
    'a problem' => [function (SmallSite $s) {
        config(['backup.public_key' => '']);
        app(ReleaseCheck::class)->run(PHP_VERSION);
    }],
    'the Docker stack' => [fn () => config(['release.stack' => 'docker'])],
]);

it('S-1879 makes the key for backups once, writes it into .env and gives the secret away', function () {
    config(['backup.public_key' => '']);
    $env = $this->site->path('.env');
    file_put_contents($env, "APP_KEY=synthetic\nBACKUP_PUBLIC_KEY=\nMAIL_HOST=mail.example.test\n");
    chmod($env, 0600);
    $this->app->when(BackupKeys::class)->needs('$env')->give($env);
    $this->actingAs($this->operator)->get('/admin/updates')->assertInertia(fn (AssertableInertia $page) => $page->where('backupKey', false));

    $made = $this->withSession(['auth.password_confirmed_at' => time()])->from('/admin/updates')->followingRedirects()->post('/admin/updates/key')->assertOk();
    $made->assertInertia(fn (AssertableInertia $page) => $page->hasFlash('backupKey.secret')->hasFlash('backupKey.verify'));
    $secret = $made->inertiaPage()['flash']['backupKey']['secret'];
    $written = (string) file_get_contents($env);
    expect($written)->toMatch('/^BACKUP_PUBLIC_KEY=\S{40,}$/m')->toMatch('/^BACKUP_SIGNING_KEY=\S{40,}$/m')->toStartWith("APP_KEY=synthetic\n")->toContain("MAIL_HOST=mail.example.test\n")->not->toContain($secret)
        ->and(AuditEntry::query()->where('action', 'backup.key_created')->sole()->context)->not->toContain($secret);
    // The secret opens what the public key closes.
    preg_match('/^BACKUP_PUBLIC_KEY=(\S+)$/m', $written, $public);
    BackupFile::encrypt($env, $this->site->path('sealed'), $public[1]);
    BackupFile::decrypt($this->site->path('sealed'), $this->site->path('opened'), $secret);
    expect(file_get_contents($this->site->path('opened')))->toBe($written);
    if (PHP_OS_FAMILY !== 'Windows') {
        expect(fileperms($env) & 0777)->toBe(0600);
    }
    // Once: the backups made with it need it.
    expect(fn () => app(BackupKeys::class)->make())->toThrow(RuntimeException::class)->and(file_get_contents($env))->toBe($written);
});

it('S-1879 unpacks beside the program, and knows what will change places', function () {
    app(Updates::class)->request($this->operator, '0.31.1');
    $this->site->write('app/Mine.php', 'by hand');
    $before = $this->site->program();
    app(Updates::class)->prepare();
    expect($this->site->program())->toBe($before)->and(is_dir($this->site->path('storage/update/work')))->toBeFalse();
    $entries = collect(json_decode((string) $this->site->read('storage/update/entries.json'), true))->pluck('had', 'path')->all();
    expect($entries)->toMatchArray(['app' => true, 'config' => false, 'public/index.php' => true, 'public/.htaccess' => true, 'VERSION' => true])
        ->not->toHaveKeys(['.env', 'storage', 'artisan', 'public', 'public/.', 'public/..']);
    // Another release than the one that was asked for.
    $this->site->release('0.31.2');
    expect(fn () => app(Updates::class)->prepare())->toThrow(RuntimeException::class, 'Another release');
});

it('S-1879 keeps the entry with version, day, who, how long and the result', function (string $step, string $action, array $state, array $row) {
    Notification::fake();
    app(Updates::class)->request($this->operator, '0.31.1');
    $this->site->state(['phase' => $action === 'finished' ? 'committed' : 'failed', 'started' => 1_000, 'closed' => 1_100, 'opened' => 1_190, 'finished' => 1_200, ...$state]);
    $this->artisan('projektrack:update:step', ['step' => $step])->assertSuccessful();
    $this->site->state(['phase' => $action === 'finished' ? 'done' : 'failed', 'told' => true]);
    $this->actingAs($this->operator)->get('/admin/updates')->assertInertia(fn (AssertableInertia $page) => $page->has('history', 1)
        ->where('history.0', fn ($entry): bool => array_intersect_key(collect($entry)->all(), $row) == $row && collect($entry)['who'] === ($action === 'taken_back' ? 'On the server' : test()->operator->name)));
    Notification::assertCount($step === 'report' ? 1 : 0);
    if ($step === 'report') {
        Notification::assertSentTo($this->operator, $action === 'failed' ? UpdateFailed::class : UpdateTakenBack::class);
    }
})->with([
    ['finish', 'finished', [], ['result' => 'finished', 'from' => '0.31.0', 'to' => '0.31.1', 'minutes' => 4, 'closed' => 2]],
    ['report', 'failed', ['failed' => 'migrate'], ['result' => 'failed', 'step' => 'migrate']],
    ['report', 'taken_back', ['by_hand' => true], ['result' => 'taken_back']],
]);

it('S-1878 tells each company what was undone, with the numbers, and names nobody', function () {
    Notification::fake();
    $id = finished($this->site, $this->operator);
    $other = Tenant::factory()->create();
    $selma = app(TenantContext::class)->run($other, fn () => updateOperator('bs'));
    app(Updates::class)->takeBack();
    // As put-back leaves it behind.
    $tenant = $this->operator->tenant_id;
    file_put_contents(app(Snapshot::class)->sinceFile($id), Crypt::encryptString(json_encode(['people' => [], 'numbers' => [$tenant => ['invoices' => ['R-7', 'R-8']]], 'audit' => [$tenant => ['seq' => 12, 'hash' => 'abc', 'kept' => 9]], 'unread' => []])));
    $this->site->state(['phase' => 'failed']);
    $this->artisan('projektrack:update:step', ['step' => 'report'])->assertSuccessful();

    $entry = AuditEntry::query()->where('action', 'update.taken_back')->sole();
    expect($entry->actor_id)->toBeNull()->and($entry->contextData())->toMatchArray(['by' => 'console', 'numbers' => ['invoices' => ['R-7', 'R-8']], 'entries_gone' => 3, 'last_seq' => 12, 'last_hash' => 'abc'])
        ->and(app(TenantContext::class)->run($other, fn () => AuditEntry::query()->where('action', 'update.taken_back')->sole()->contextData()))->toMatchArray(['numbers' => []]);
    $text = fn (User $to): string => stripslashes(implode(' ', Notification::sent($to, UpdateTakenBack::class)->sole()->toMail($to)->introLines));
    expect($text($this->operator))->toContain('R-7, R-8')->toContain('0.31.0')->and($text($selma))->not->toContain('R-7')->toContain('nijedan broj');
    expect(is_file(app(Snapshot::class)->sinceFile($id)))->toBeFalse();
});

it('S-1879 withdraws a request that nobody works on', function () {
    askForUpdate($this->operator);
    $lock = fopen($this->site->path('storage/update/lock'), 'c');
    flock($lock, LOCK_EX);
    $this->post('/admin/updates/withdraw');
    expect(Updates::active(app(Place::class)))->toBeTrue();
    fclose($lock);

    $this->post('/admin/updates/withdraw')->assertRedirect();
    expect(Updates::active(app(Place::class)))->toBeFalse()->and(is_file($this->site->path('storage/update/due')))->toBeFalse()
        ->and(AuditEntry::query()->where('action', 'update.withdrawn')->sole()->contextData())->toEqual(['from' => '0.31.0', 'to' => '0.31.1']);
    askForUpdate($this->operator);
    expect($this->site->state()['phase'])->toBe('requested');
});

it('S-1878 asks for nothing and deletes nothing while an update works', function () {
    $id = finished($this->site, $this->operator);
    $lock = fopen($this->site->path('storage/update/lock'), 'c');
    flock($lock, LOCK_EX);
    $updates = app(Updates::class);
    foreach ([fn () => $updates->request($this->operator, '0.31.2'), fn () => $updates->takeBack(), fn () => $updates->forget()] as $do) {
        expect($do)->toThrow(RuntimeException::class);
    }
    $updates->forgetOld();
    fclose($lock);
    expect($this->site->state()['phase'])->toBe('done')->and(is_file(app(Snapshot::class)->file($id)))->toBeTrue();
});

it('S-1880 leaves no plain data of a step that was ended in the middle', function () {
    app(Updates::class)->request($this->operator, '0.31.1');
    $this->site->state(['phase' => 'failed', 'failed' => 'snapshot', 'started' => 1_000, 'finished' => 1_200]);
    $left = storage_path('framework/backup-0011223344556677');
    File::ensureDirectoryExists($left);
    File::put($left.'/users.jsonl', 'synthetic');
    $this->site->write('storage/logs/update.log', 'why');
    $this->artisan('projektrack:update:step', ['step' => 'report'])->assertSuccessful();
    // The mail says that the log tells why.
    expect(is_dir($left))->toBeFalse()->and($this->site->read('storage/logs/update.log'))->toBe('why');
});

it('S-1880 writes a mail with the step that failed, without data or passwords', function (string $locale) {
    app(TenantContext::class)->run($this->operator->tenant, function () use ($locale) {
        $this->operator->forceFill(['locale' => $locale])->save();
        foreach (['prepare', 'backup', 'close', 'snapshot', 'exchange', 'migrate', 'check'] as $step) {
            $mail = (new UpdateFailed('0.31.0', '0.31.1', $step))->toMail($this->operator);
            // Dots are written as "\." for the mail.
            $texts[] = stripslashes(implode(' ', $mail->introLines));
            expect(end($texts))->toContain('0.31.0')->not->toContain($step.'}');
        }
        expect(array_unique($texts))->toHaveCount(7);
    });
})->with(['en', 'bs', 'de', 'ar']);

it('S-1878 says since when people work with the new version, and asks for the version to go back to', function () {
    finished($this->site, $this->operator);
    // The scheduler takes it up in the test: only the request is made here.
    $this->artisan('projektrack:update:back')->expectsOutputToContain('Everything that was entered')
        ->expectsQuestion('Type the version to go back to (0.31.0)', '0.31.1')->expectsOutputToContain('Nothing was changed.')->assertFailed();
    expect($this->site->state()['phase'])->toBe('done');

    app(Updates::class)->takeBack();
    expect($this->site->state())->toMatchArray(['phase' => 'back', 'by_hand' => true, 'from' => '0.31.0'])->and(is_file($this->site->path('storage/update/due')))->toBeTrue();
});

it('S-1878 goes back for 24 hours at most', function () {
    $id = finished($this->site, $this->operator);
    $this->artisan('projektrack:update:confirm', ['--old' => true])->assertSuccessful();
    expect(app(Updates::class)->last())->toMatchArray(['from' => '0.31.0', 'to' => '0.31.1'])->and(is_dir($this->site->path('storage/update/old')))->toBeTrue();

    $this->site->state(['opened' => time() - 86_500]);
    $this->artisan('projektrack:update:back', ['--to' => '0.31.0'])->assertFailed();
    $this->artisan('projektrack:update:confirm', ['--old' => true])->assertSuccessful();
    expect(glob(Snapshot::folder().'/*'))->toBe([])->and(is_dir($this->site->path('storage/update/old')))->toBeFalse()->and($id)->not->toBe('');
});

it('S-1878 deletes snapshot, key and the version before when the update is confirmed', function () {
    finished($this->site, $this->operator);
    $this->site->write('storage/logs/update.log', 'what it said');
    // Until then no other update begins.
    expect(array_column(app(ReleaseCheck::class)->run(PHP_VERSION)['problems'], 'key'))->toContain('previous');
    $this->actingAs($this->operator)->get('/admin/updates')->assertInertia(fn (AssertableInertia $page) => $page->where('last.from', '0.31.0')->where('last.command', 'php artisan projektrack:update:back'));
    // A session alone is not enough for that.
    $this->post('/admin/updates/confirm');
    expect(is_dir($this->site->path('storage/update/old')))->toBeTrue();
    $this->withSession(['auth.password_confirmed_at' => time()])->post('/admin/updates/confirm')->assertRedirect();
    expect(glob(Snapshot::folder().'/*'))->toBe([])->and(is_dir($this->site->path('storage/update/old')))->toBeFalse()->and(is_file($this->site->path('storage/logs/update.log')))->toBeFalse()
        ->and(AuditEntry::query()->where('action', 'update.confirmed')->count())->toBe(1)->and(app(Updates::class)->last())->toBeNull();
});

it('S-1878 never deletes a snapshot that is still needed, and warns when one is older than a day', function (string $phase) {
    $id = finished($this->site, $this->operator);
    $this->site->state(['phase' => $phase, 'opened' => time() - 90_000]);
    $this->artisan('projektrack:update:confirm', ['--old' => true])->assertSuccessful();
    $this->artisan('projektrack:update:confirm')->assertFailed();
    expect(is_file(app(Snapshot::class)->file($id)))->toBeTrue();

    $finding = fn (string $check) => collect(app(UpdateFindings::class)->findings())->firstWhere('check', $check);
    expect($finding('update_snapshot')->ok)->toBeTrue();
    touch(app(Snapshot::class)->file($id), time() - 100_000);
    clearstatcache();
    expect($finding('update_snapshot')->ok)->toBeFalse()->and($finding('update_stuck')?->ok)->toBe($phase === 'stuck' ? false : null);
})->with(['back', 'stuck', 'running']);

it('S-1879 shows the notes of the release only after the check', function () {
    $this->actingAs($this->operator)->get('/admin/updates')->assertInertia(fn (AssertableInertia $page) => $page->where('release.check.ok', true));
    File::delete(VersionList::folder().'/projektrack-0.31.1.zip');
    $this->get('/admin/updates')->assertInertia(fn (AssertableInertia $page) => $page->where('release.check', null));
});
