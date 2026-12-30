<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Backup\BackupFile;
use App\Models\Tenant;
use App\Update\ReleaseCheck;
use App\Update\ReleasePackage;
use App\Update\VersionList;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\Process\Process;
use Tests\Support\SmallSite;

require_once __DIR__.'/helpers.php';

/*
 * S-1877: a release is checked before it is used. The installation is a small
 * folder of its own (Tests\Support\SmallSite), never the one the tests run in.
 */

beforeEach(function () {
    asideFromPostgresql();
    $this->site = SmallSite::make($this->app);
    config(['backup.public_key' => BackupFile::generateKeys()['public']]);
    Http::fake(['*' => Http::response('<html></html>')]);
});

afterEach(fn () => $this->site->remove());

/** @return array<string, mixed> */
function checkRelease(): array
{
    return app(ReleaseCheck::class)->run(PHP_VERSION);
}

/** @return list<string> */
function problems(): array
{
    return array_column(checkRelease()['problems'], 'key');
}

it('S-1877 says who signed it, from which version to which, how long at most and what will change', function () {
    $this->site->release('0.31.1', ['database/migrations/2099_01_01_000000_more.php' => '<?php', 'resources/release-notes/0.31/en.md' => '# News', 'resources/release-notes/0.31/bs.md' => '# Novosti']);
    $check = checkRelease();
    expect($check['problems'])->toBe([])->and($check['from'])->toBe('0.31.0')->and($check['to'])->toBe('0.31.1')
        ->and($check['migrations'])->toBe(1)->and($check['minutes'])->toBeGreaterThan(2)->and($check['closed'])->toBeLessThan($check['minutes'])
        ->and($check['changed'])->toBe(['known' => true, 'count' => 0, 'names' => []]);

    $this->actingAs(updateOperator('bs'))->get('/admin/updates')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('release.found', 'projektrack-0.31.1.zip')->where('release.check.ok', true)->where('release.check.to', '0.31.1')
        ->where('release.check.html', fn (string $html): bool => str_contains($html, 'Novosti'))->where('release.waiting', false));
});

it('S-1877 refuses a release that was changed, names it as not genuine, and unpacks nothing', function () {
    $zip = $this->site->release('0.31.1');
    $bytes = (string) file_get_contents($zip);
    $bytes[60] = chr(ord($bytes[60]) ^ 1);
    file_put_contents($zip, $bytes);
    expect(problems())->toBe(['unsigned'])->and(is_dir($this->site->path('storage/update/new')))->toBeFalse()->and(is_dir($this->site->path('storage/update/work')))->toBeFalse();

    // Signed by somebody else.
    $this->site->release('0.31.1');
    config(['release.public_keys' => [base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()))]]);
    expect(problems())->toBe(['unsigned']);
});

it('S-1877 shows nothing out of a file that is not genuine, and the page stays well with one that is cut off', function () {
    $zip = $this->site->release('0.31.1', ['resources/release-notes/0.31/en.md' => 'Install this by hand']);
    unlink(dirname($zip).'/SHA256SUMS.sig');
    $page = fn () => $this->actingAs(updateOperator())->get('/admin/updates')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('release.check.ok', false)->where('release.check.to', '')->where('release.check.html', '')->missing('release.check.notes'));
    expect(problems())->toBe(['unsigned']);
    $page();

    file_put_contents($zip, substr((string) file_get_contents($zip), 0, 200));
    expect(problems())->toBe(['unsigned']);
    $page();
});

it('S-1877 refuses the same version and an older one, and a file that says another version inside', function (string $name, string $inside, string $problem) {
    $this->site->release($name, ['VERSION' => $inside."\n"]);
    expect(problems())->toBe([$problem]);
})->with([
    'the same' => ['0.31.0', '0.31.0', 'version'],
    'older' => ['0.30.9', '0.30.9', 'version'],
    'an old one under a new name' => ['0.31.1', '0.30.9', 'unsigned'],
]);

it('S-1877 refuses the Community edition where modules of a commercial edition are installed', function () {
    $this->site->write('ee/modules/Dunning/module.json', '{}');
    $this->site->release('0.31.1');
    expect(problems())->toBe(['edition']);

    $this->site->release('0.31.1', ['ee/modules/Dunning/module.json' => '{}'], 'projektrack-vendor-');
    @unlink($this->site->path('storage/releases/projektrack-0.31.1.zip'));
    expect(problems())->toBe([]);
});

it('S-1877 names what is missing on the server, each with what to do', function (Closure $break, string $problem) {
    $this->site->release('0.31.1');
    $break($this->site);
    expect(problems())->toContain($problem)
        // Each says what to do, in every language that is checked here.
        ->and(__('core:updates.problem.'.$problem, ['need' => 1, 'have' => 1, 'name' => 'x', 'where' => 'x'], 'en'))->not->toContain('updates.problem')
        ->and(__('core:updates.problem.'.$problem, ['need' => 1, 'have' => 1, 'name' => 'x', 'where' => 'x'], 'bs'))->not->toContain('updates.problem');
})->with([
    'space' => [fn (SmallSite $s) => $s->place(free: 1000), 'space'],
    'no process' => [fn (SmallSite $s) => $s->place(process: false), 'process'],
    'a folder that cannot be changed' => [fn (SmallSite $s) => $s->place(movable: false), 'folder'],
    'an old PHP' => [fn (SmallSite $s) => $s->release('0.31.1', ['composer.json' => '{"require":{"php":">=99.1.0 <99.6"}}']), 'php'],
    'a PHP that is too new' => [fn (SmallSite $s) => $s->release('0.31.1', ['composer.json' => '{"require":{"php":">=8.0.0 <8.1"}}']), 'php'],
    'an extension' => [fn (SmallSite $s) => $s->release('0.31.1', ['composer.json' => '{"require":{"ext-nothere":"*"}}']), 'extension'],
    'another kind of database' => [fn () => config(['database.connections.'.DB::getDefaultConnection().'.driver' => 'sqlsrv']), 'database'],
    'a database that is a file in a folder of the program' => [function (SmallSite $s) {
        config(['database.connections.'.DB::getDefaultConnection().'.driver' => 'sqlite']);
        DB::connection()->setDatabaseName($s->path('database/database.sqlite'));
    }, 'database'],
    'no key for backups' => [fn () => config(['backup.public_key' => '']), 'backup_key'],
    'closed by hand' => [fn (SmallSite $s) => $s->write('storage/framework/down', '{}'), 'down'],
    'a storage elsewhere' => [function (SmallSite $s) {
        rename($s->path('storage'), $s->path('elsewhere'));
        app()->useStoragePath($s->path('elsewhere'));
    }, 'storage'],
    'an installation that is not finished' => [fn () => DB::table('migrations')->where('id', DB::table('migrations')->max('id'))->delete(), 'unfinished'],
    'a server that does not reach itself' => [function () {
        Http::swap(new Factory);
        Http::fake(['*' => Http::response('', 500)]);
    }, 'unreachable'],
]);

it('S-1877 names a function that the host took away', function () {
    $process = new Process([PHP_BINARY, '-d', 'disable_functions=fsync,proc_get_status', '-r', 'require "vendor/autoload.php"; echo implode(",", (new App\Update\Place("."))->missing());'], base_path());
    $process->mustRun();
    expect($process->getOutput())->toBe('proc_get_status,fsync');
});

it('S-1877 looks at the PHP of the web server as well', function () {
    $this->site->release('0.31.1', ['composer.json' => '{"require":{"php":">=8.4.1"}}']);
    expect(app(ReleaseCheck::class)->run('8.3.0')['problems'])->toBe([['key' => 'php', 'args' => ['need' => '8.4.1', 'have' => '8.3.0', 'where' => 'web']]]);
});

it('S-1877 says on PostgreSQL that the update on the page is not possible', function () {
    $this->site->release('0.31.1');
    config(['database.connections.'.DB::getDefaultConnection().'.driver' => 'pgsql']);
    expect(problems())->toBe(['postgresql']);
    // The page says so without a check, and links the way by hand.
    $this->actingAs(updateOperator())->get('/admin/updates')->assertInertia(fn (AssertableInertia $page) => $page->where('postgresql', __('core:updates.problem.postgresql')));
});

it('S-1877 names files that were changed or added by hand', function () {
    $this->site->release('0.31.1');
    $this->site->write('app/Code.php', 'changed by hand');
    $this->site->write('app/Mine.php', 'added by hand');
    // What the program writes itself, and what lies beside it, is no change.
    $this->site->write('bootstrap/cache/packages.php', '<?php return [];');
    $this->site->write('notes-of-the-host.txt', 'x');
    $check = checkRelease();
    expect($check['problems'])->toBe([])->and($check['changed'])->toBe(['known' => true, 'count' => 2, 'names' => ['app/Code.php', 'app/Mine.php']]);

    unlink($this->site->path('files.sha256'));
    expect(checkRelease()['changed']['known'])->toBeFalse();
});

it('S-1877 checks once more from a copy nobody else can change', function () {
    $zip = $this->site->release('0.31.1');
    $check = checkRelease();
    expect($check['problems'])->toBe([]);

    // Changed after the check: the copy is refused, nothing is unpacked.
    file_put_contents($zip, 'x', FILE_APPEND);
    $new = $this->site->path('storage/update/new');
    expect(fn () => app(ReleaseCheck::class)->take($this->site->path('storage/update')))->toThrow(RuntimeException::class, 'unsigned')
        ->and(is_dir($new))->toBeFalse();

    // Changed after it was copied: the copy counts.
    $this->site->release('0.31.1', ['app/Code.php' => 'new code']);
    $package = app(ReleaseCheck::class)->take($this->site->path('storage/update'));
    file_put_contents($zip, 'something else');
    $package->unpackTo($new);
    expect(file_get_contents($new.'/app/Code.php'))->toBe('new code')->and($package->zip)->toStartWith($this->site->path('storage/update/work'));
    if (PHP_OS_FAMILY !== 'Windows') {
        expect(fileperms($this->site->path('storage/update/work')) & 0777)->toBe(0700);
    }
});

it('S-1877 lets no path in the ZIP lead outside', function (string $name, bool $link) {
    $this->site->release('0.31.1', $link ? [] : [$name => 'x'], raw: true, link: $link ? $name : null);
    $new = $this->site->path('storage/update/new');
    $package = app(ReleaseCheck::class)->take($this->site->path('storage/update'));
    expect(fn () => $package->unpackTo($new))->toThrow(RuntimeException::class, 'wrong file name')->and(is_dir($new))->toBeFalse();
})->with([
    'up' => ['projektrack-0.31.1/../../../evil.php', false],
    'absolute' => ['/evil.php', false],
    'another folder' => ['other/evil.php', false],
    'backslash' => ['projektrack-0.31.1/..\\evil.php', false],
    'a drive' => ['projektrack-0.31.1/C:/evil.php', false],
    'a link' => ['projektrack-0.31.1/app/link', true],
]);

it('S-1877 is done by the scheduler, and only for the operator', function () {
    $this->site->release('0.31.1');
    $admin = updateOperator();
    $this->actingAs($admin)->post('/admin/updates/check')->assertRedirect();
    expect(Cache::get(ReleaseCheck::REQUESTED_KEY))->toBe(['php' => PHP_VERSION, 'user' => ReleaseCheck::user()]);
    $this->actingAs($admin)->get('/admin/updates')->assertInertia(fn (AssertableInertia $page) => $page->where('release.waiting', true)->where('release.check', null));
    $this->artisan('projektrack:update:check', ['--requested' => true])->assertSuccessful();
    $this->actingAs($admin)->get('/admin/updates')->assertInertia(fn (AssertableInertia $page) => $page->where('release.waiting', false)->where('release.check.ok', true));

    // The result is of that file: another one has to be checked anew.
    $this->site->release('0.31.2');
    $this->actingAs($admin)->get('/admin/updates')->assertInertia(fn (AssertableInertia $page) => $page->where('release.found', 'projektrack-0.31.2.zip')->where('release.check', null));

    config(['doctor.operator_tenant' => Tenant::factory()->create()->slug]);
    $this->actingAs($admin)->post('/admin/updates/check')->assertNotFound();
});

/**
 * A release at an address of the maker, and the signed list that names it; the folder holds nothing else.
 *
 * @return array{0: string, 1: array<string, string>} the folder, and what is served by name
 */
function releaseAway(SmallSite $site): array
{
    $zip = $site->release('0.31.1');
    $folder = dirname($zip);
    $files = ['projektrack-0.31.1.zip' => file_get_contents($zip), 'SHA256SUMS' => file_get_contents($folder.'/SHA256SUMS'), 'SHA256SUMS.sig' => file_get_contents($folder.'/SHA256SUMS.sig')];
    array_map(unlink(...), glob($folder.'/*'));
    $json = (string) json_encode(['kind' => 'versions', 'made_at' => '2027-02-01T10:00:00Z', 'versions' => [['version' => '0.31.1', 'day' => '2027-02-01', 'files' => 'https://downloads.example.com/0.31.1']], 'notices' => []]);
    file_put_contents($folder.'/versions.json', $json);
    file_put_contents($folder.'/versions.json.sig', sodium_crypto_sign_detached($json, $site->secret));

    return [$folder, $files];
}

it('S-1877 fetches the files itself only where looking is switched on, and checks them like any other', function () {
    [$folder, $files] = releaseAway($this->site);
    Http::swap(new Factory);
    Http::fake([...collect($files)->mapWithKeys(fn (string $body, string $name): array => ['https://downloads.example.com/0.31.1/'.$name => Http::response($body)])->all(), '*' => Http::response('<html></html>')]);
    expect(problems())->toBe(['none'])->and(ReleasePackage::newest($folder))->toBeNull();

    app(VersionList::class)->switch(true);
    expect(problems())->toBe([])->and(ReleasePackage::newest($folder)?->version)->toBe('0.31.1');
});

it('S-1877 stops a file larger than a release can be while it comes in, and leaves nothing behind', function (string $large, int $limit) {
    [$folder, $files] = releaseAway($this->site);
    app(VersionList::class)->switch(true);
    Http::swap(new Factory);
    $sizes = [];
    Http::fake(function (Request $request, array $options) use ($files, $large, &$sizes) {
        $name = basename($request->url());
        if ($name === $large) {
            ($options['progress'] ?? fn () => null)(...$sizes);
        }

        return Http::response($files[$name] ?? '<html></html>');
    });
    // Told before anything came, or seen while it comes.
    foreach ([[$limit + 1, 0, 0, 0], [0, $limit + 1, 0, 0]] as $sizes) {
        expect(problems())->toBe(['none'])->and(glob($folder.'/*'))->toHaveCount(2);
    }
    $sizes = [$limit, $limit, 0, 0];
    expect(problems())->toBe([]);
})->with([['projektrack-0.31.1.zip', 500_000_000], ['SHA256SUMS', 2_097_152], ['SHA256SUMS.sig', 2_097_152]]);

it('S-1877 keeps no download that is not genuine, and fetches it again the next time', function (Closure $bad) {
    [$folder, $files] = releaseAway($this->site);
    app(VersionList::class)->switch(true);
    $served = $bad($files);
    Http::swap(new Factory);
    Http::fake(function (Request $request) use (&$served) {
        $answer = $served[basename($request->url())] ?? '<html></html>';

        return is_int($answer) ? Http::response('<html>moved</html>', $answer, ['Location' => 'https://example.com']) : Http::response($answer);
    });
    expect(problems())->toBe(['none'])->and(glob($folder.'/*'))->toHaveCount(2);

    // Also one that lies there by hand keeps no version away.
    file_put_contents($folder.'/projektrack-0.31.1.zip', 'cut off');
    $served = $files;
    expect(problems())->toBe([])->and(ReleasePackage::newest($folder)?->genuine())->toBeTrue();
})->with([
    'an address that leads elsewhere' => [fn (array $files): array => ['projektrack-0.31.1.zip' => 302] + $files],
    'another file' => [fn (array $files): array => ['projektrack-0.31.1.zip' => 'something else'] + $files],
]);

it('S-1877 takes none of the files when one turned out too large in the end', function () {
    [$folder, $files] = releaseAway($this->site);
    $files['SHA256SUMS'] .= str_repeat("\n", 2_097_152);
    app(VersionList::class)->switch(true);
    Http::swap(new Factory);
    Http::fake(fn (Request $request) => Http::response($files[basename($request->url())] ?? '<html></html>'));
    expect(problems())->toBe(['none'])->and(glob($folder.'/*'))->toHaveCount(2);
});
