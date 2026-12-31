<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Backup\BackupFile;
use App\Http\Controllers\InstallerController;
use App\Installation\Installation;
use App\Installation\InstallerState;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\ResetPasswordLink;
use App\Tenancy\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\Support\InstallerPages;

/*
 * S-1875: tables, keys for backups, the scheduler and the company on the
 * pages after the server is set up. The database is an own one, empty at
 * first, so this holds on every database of the test matrix.
 */

uses(InstallerPages::class);

beforeEach(function () {
    $this->unpack();
    $this->emptyDatabase();
    $this->servers();
    $this->enter();
    $this->send($this->connections());
    $this->restart();
});

afterEach(fn () => $this->tidy());

/** As if the steps before were done. */
function done(array $steps): void
{
    app(InstallerState::class)->set($steps);
}

function company(array $other = []): array
{
    return $other + ['company' => 'Primjer d.o.o.', 'country' => 'BA', 'locale' => 'bs', 'currency' => 'BAM', 'admin_name' => 'Amra Primjer', 'admin_email' => 'Amra@example.com'];
}

/** The tables without the steps of the page. */
function allTables(): void
{
    app(Installation::class)->makeTables(600);
    test()->artisan('projektrack:permissions:sync');
    done(['rights' => true, 'prepared' => true]);
}

it('makes the tables in steps that end in time, each of which can be sent again (S-1875)', function () {
    $total = app(Installation::class)->tables()['total'];
    expect($total)->toBeGreaterThan(40);
    $this->get(self::AT.'/install')->assertSee('<progress id="done" max="'.($total + 2).'" value="0"', false)->assertSee('data-go-on', false)->assertSee('src="/install/steps.js"', false);

    // No time at all: one migration for each request, and the next one goes on behind it.
    app(Installation::class)->makeTables(0);
    app(Installation::class)->makeTables(0);
    expect(DB::connection('fresh')->table('migrations')->count())->toBe(2);
    $this->get(self::AT.'/install')->assertSee('value="2"', false);
    expect((new ReflectionClassConstant(InstallerController::class, 'SECONDS'))->getValue())->toBeLessThanOrEqual(15);

    $requests = 0;
    while (str_contains((string) $this->get(self::AT.'/install')->getContent(), 'data-go-on')) {
        $this->send()->assertRedirect('/install');
        expect(++$requests)->toBeLessThan(60);
    }

    expect(DB::connection('fresh')->table('migrations')->count())->toBe($total)
        ->and(DB::connection('fresh')->table('permissions')->count())->toBeGreaterThan(10)
        ->and(glob($this->dir.'/strings/*.php'))->not->toBeEmpty();
    $this->get(self::AT.'/install')->assertSee('tajni', false);
});

it('says that a step failed, without the answer of the database, and goes on after it (S-1875)', function () {
    Log::spy();
    mkdir($this->dir.'/broken');
    $file = $this->dir.'/broken/0000_01_01_000000_synthetic_broken.php';
    file_put_contents($file, "<?php\n\nreturn new class extends Illuminate\\Database\\Migrations\\Migration\n{\n    public function up(): void\n    {\n        throw new RuntimeException('synthetic answer of the server');\n    }\n};\n");
    app('migrator')->path($this->dir.'/broken');

    $this->send()->assertStatus(500)->assertSee('Ovaj korak nije uspio')->assertDontSee('synthetic answer')->assertDontSee('data-go-on', false)->assertSee('Pokušaj ponovo');
    Log::shouldHaveReceived('error')->once();
    expect(DB::connection('fresh')->table('migrations')->count())->toBe(0);

    unlink($file);
    $this->send()->assertRedirect('/install');
    expect(DB::connection('fresh')->table('migrations')->count())->toBeGreaterThan(0);
});

it('refuses while the command runs, and the command while the page does (S-1875)', function () {
    $lock = app(Installation::class)->lock();
    try {
        $this->send()->assertConflict()->assertSee('je u toku');
        config(['app.key' => $this->usual['app.key']]);
        $this->artisan('projektrack:install')->expectsOutputToContain('Another installation or update is running')->assertFailed();
    } finally {
        app(Installation::class)->unlock($lock);
    }
    expect(DB::connection('fresh')->getSchemaBuilder()->hasTable('migrations'))->toBeFalse();
});

it('holds the lock while a step runs (S-1875)', function () {
    $held = null;
    $installation = Mockery::mock(Installation::class, [$this->app, app(InstallerState::class)])->makePartial();
    $installation->shouldReceive('makeTables')->once()->andReturnUsing(function () use (&$held): void {
        $held = (new Installation($this->app, app(InstallerState::class)))->lock() === null;
    });
    $this->app->instance(Installation::class, $installation);

    $this->send()->assertRedirect('/install');
    expect($held)->toBeTrue();
});

it('gives the secret key for backups once as a file and keeps only the open one (S-1875)', function () {
    done(['prepared' => true]);
    $before = $this->environment();
    $this->get(self::AT.'/install')->assertSee('bez njega se nijedan backup ne može pročitati')->assertSee('backup se ne pravi');

    $file = $this->send(['choice' => 'make'])->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="backup-secret-key.txt"');
    expect($file->headers->get('Cache-Control'))->toContain('no-store');
    [, $secret, , , $verify] = explode("\r\n", (string) $file->getContent());

    $env = $this->environment();
    // Everything else in the file is as it was, the key of the application above all.
    expect(array_diff_assoc($env, $before))->toHaveKeys(['BACKUP_PUBLIC_KEY', 'BACKUP_SIGNING_KEY'])->toHaveCount(2)
        ->and((string) file_get_contents($this->dir.'/.env'))->not->toContain($secret)
        ->and((string) file_get_contents(storage_path('app/install-state.json')))->not->toContain($secret);

    // The keys belong together.
    file_put_contents($this->dir.'/plain', 'synthetic');
    BackupFile::encrypt($this->dir.'/plain', $this->dir.'/sealed', (string) $env['BACKUP_PUBLIC_KEY'], (string) $env['BACKUP_SIGNING_KEY']);
    BackupFile::decrypt($this->dir.'/sealed', $this->dir.'/opened', $secret, $verify);
    expect(file_get_contents($this->dir.'/opened'))->toBe('synthetic');

    $this->get(self::AT.'/install')->assertSee('Ključevi su napravljeni')->assertDontSee($secret);
    $this->send(['choice' => 'go'])->assertRedirect('/install');
    $this->get(self::AT.'/install')->assertSee('schedule:run', false);
});

it('goes on without backups when somebody wants that (S-1875)', function () {
    done(['prepared' => true]);
    $before = file_get_contents($this->dir.'/.env');

    $this->send(['choice' => 'go'])->assertRedirect('/install');

    expect(file_get_contents($this->dir.'/.env'))->toBe($before);
    $this->get(self::AT.'/install')->assertSee('schedule:run', false);
});

it('shows the line for the scheduler and says when it has run (S-1875)', function () {
    done(['prepared' => true, 'backup' => 'done']);
    $page = $this->get(self::AT.'/install')->assertSee('se još nije pokrenuo')->assertSee('data-look-again', false);
    preg_match('#<pre[^>]*><code>(.*)</code></pre>#', (string) $page->getContent(), $line);
    $line = html_entity_decode($line[1], ENT_QUOTES);
    expect($line)->toStartWith('* * * * * ')->toEndWith(' schedule:run >/dev/null 2>&1')->toContain(base_path('artisan'))->toContain('php');

    // What the line starts.
    $task = fn () => collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'installer');
    expect($task()->expression)->toBe('* * * * *')->and($task()->filtersPass($this->app))->toBeTrue();
    $task()->run($this->app);

    $this->get(self::AT.'/install')->assertSee('Red se pokrenuo. Sve je spremno.');
    // It says so once; afterwards the task has nothing to do.
    expect($task()->filtersPass($this->app))->toBeFalse();
});

it('creates the company, shows the link for the password once and closes for good (S-1875)', function () {
    allTables();
    done(['backup' => 'done', 'went_on' => true]);
    Notification::fake();
    $this->get(self::AT.'/install')->assertSee('name="admin_email"', false)->assertSee('Bosna i Hercegovina');

    $form = company();
    $page = $this->send($form)->assertOk()->assertSee('Primjer d.o.o.')->assertSee('60 minuta');
    preg_match('#href="(https://app\.example\.com/reset-password/([^"?]+)\?email=([^"]+))"#', html_entity_decode((string) $page->getContent()), $link);
    expect($link)->not->toBeEmpty()->and(urldecode($link[3]))->toBe('amra@example.com')
        ->and($page->headers->getCookies()[0]->isCleared())->toBeTrue()
        // Nothing of the page is asked for afterwards: the installer does not answer any more.
        ->and((string) $page->getContent())->not->toContain('src=');

    $tenant = Tenant::query()->sole();
    expect($tenant->only(['name', 'slug', 'country_code', 'default_locale', 'base_currency', 'timezone', 'edition']))->toBe(['name' => 'Primjer d.o.o.', 'slug' => 'primjer-doo', 'country_code' => 'BA', 'default_locale' => 'bs', 'base_currency' => 'BAM', 'timezone' => 'Europe/Sarajevo', 'edition' => 'community'])
        ->and(DB::table('tenant_domains')->pluck('host')->all())->toBe(['app.example.com'])
        ->and(DB::table('audit_log')->where('action', 'tenant.created')->count())->toBe(1);
    app(TenantContext::class)->run($tenant, function () use ($link): void {
        $admin = User::query()->sole();
        expect($admin->name)->toBe('Amra Primjer')->and(Password::broker()->tokenExists($admin, $link[2]))->toBeTrue();
        // The mail has the same link, not a second one that would end the first.
        Notification::assertSentTo($admin, ResetPasswordLink::class, fn (ResetPasswordLink $mail): bool => $mail->token === $link[2]);
    });

    expect(storage_path('app/installed'))->toBeFile()->and(storage_path('app/install-code.txt'))->not->toBeFile()->and(storage_path('app/install-state.json'))->not->toBeFile();
    config(['session.driver' => 'array']);
    $this->get(self::AT.'/install')->assertNotFound()->assertDontSee('reset-password');
    $this->post(self::AT.'/install', $form)->assertNotFound();
    expect(Tenant::query()->count())->toBe(1);
});

it('names a wrong field of the company at the field and keeps what was typed (S-1875)', function (string $field, string $value) {
    allTables();
    done(['backup' => 'done', 'went_on' => true]);

    $this->send(company([$field => $value]))->assertUnprocessable()->assertSee('id="'.$field.'-error"', false)->assertSee('Amra Primjer');
    expect(Tenant::query()->count())->toBe(0);
})->with([
    'no name' => ['company', ''],
    'no country' => ['country', 'XX'],
    'a language nobody has read' => ['locale', 'fr'],
    'a currency nobody offers' => ['currency', 'XXX'],
    'no address' => ['admin_email', 'amra'],
]);

it('keeps the company and the link when the mail cannot be handed over (S-1875)', function () {
    allTables();
    done(['backup' => 'done', 'went_on' => true]);
    Notification::shouldReceive('send')->andThrow(new RuntimeException('synthetic answer'));

    $this->send(company())->assertOk()->assertSee('/reset-password/')->assertDontSee('synthetic answer')->assertDontSee('Isti link');
    expect(Tenant::query()->count())->toBe(1)->and(storage_path('app/installed'))->toBeFile();
});

it('opens for nobody when a company came into the database by the command (S-1875)', function () {
    allTables();
    DB::table('tenants')->insert(['id' => '01kdaaaaaaaaaaaaaaaaaaaaaa', 'slug' => 'other', 'name' => 'Other', 'status' => 'active', 'country_code' => 'BA', 'default_locale' => 'bs', 'base_currency' => 'BAM', 'timezone' => 'UTC', 'region' => 'eu', 'edition' => 'community', 'created_at' => now(), 'updated_at' => now()]);

    $this->get(self::AT.'/install')->assertNotFound();
    expect(storage_path('app/installed'))->toBeFile();
});

it('answers like any unknown address for ever, also when .env is gone (S-1875)', function () {
    app(Installation::class)->close();
    config(['session.driver' => 'array']);
    DB::purge('fresh');
    config(['database.default' => $this->usual['database.default']]);

    // In use: the page for an unknown address of a company that is there.
    $answer = fn (string $path): array => [($response = $this->get('https://localhost'.$path))->getStatusCode(), preg_replace('/nonce="[^"]*"/', '', (string) $response->getContent())];
    expect($answer('/install'))->toBe($answer('/nothing-here'))->and($answer('/install')[0])->toBe(404)
        ->and($answer('/install/steps.js'))->toBe($answer('/nothing-here'));

    // .env lost: the mark says that something was installed here.
    unlink($this->dir.'/.env');
    config(['app.key' => null, 'database.default' => 'nowhere']);
    foreach (['/install', '/nothing-here', '/', '/login'] as $path) {
        expect($answer($path))->toBe([404, 'Not Found']);
    }
    $this->post('https://localhost/install', ['step' => 'code', 'code' => 'x'])->assertNotFound();
    expect(storage_path('app/install-code.txt'))->not->toBeFile();
});

it('writes neither the password of the database nor that of an account into its files (S-1875)', function () {
    allTables();
    done(['backup' => 'done', 'went_on' => true]);
    Notification::fake();
    $this->send(company());

    $admin = DB::table('users')->first();
    expect(Hash::isHashed($admin->password))->toBeTrue();
    foreach (glob($this->dir.'/storage/{app,framework,logs}/*', GLOB_BRACE) as $file) {
        expect(is_dir($file) ? '' : (string) file_get_contents($file))->not->toContain('Synthetic-');
    }
});
