<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Doctor\Doctor;
use App\Doctor\Finding;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\SecurityNotice;
use App\Update\UpdateFindings;
use App\Update\VersionList;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Inertia\Testing\AssertableInertia;

require_once __DIR__.'/helpers.php';

/*
 * S-1876: new versions and security notices, from a file signed with the key of the releases.
 */

const LIST_URL = 'https://updates.example.com/versions.json';

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/updates-'.bin2hex(random_bytes(6));
    mkdir($this->dir.'/framework', 0700, true);
    mkdir($this->dir.'/logs');
    $this->app->useStoragePath($this->dir);
    $this->pair = sodium_crypto_sign_keypair();
    config([
        'app.version' => '0.31.0',
        'release.public_keys' => [base64_encode(sodium_crypto_sign_publickey($this->pair))],
        'release.list_url' => LIST_URL,
    ]);
    Notification::fake();
});

afterEach(fn () => File::deleteDirectory($this->dir));

/**
 * @param  array<string, mixed>  $changes
 * @return array{0: string, 1: string} the file and its signature
 */
function versionList(array $changes = [], ?string $secret = null): array
{
    $json = (string) json_encode([
        'kind' => 'versions',
        'made_at' => '2027-02-01T10:00:00Z',
        'versions' => [
            ['version' => '0.31.0', 'day' => '2027-01-20', 'notes' => ['en' => '# Old']],
            ['version' => '0.31.1', 'day' => '2027-02-01', 'notes' => ['en' => "# Repairs\n\n<script>x</script>", 'bs' => '# Popravke']],
        ],
        'notices' => [],
        ...$changes,
    ]);

    return [$json, sodium_crypto_sign_detached($json, $secret ?? sodium_crypto_sign_secretkey(test()->pair))];
}

function hole(string $severity = 'high', string $number = 'PT-2027-01'): array
{
    return ['number' => $number, 'severity' => $severity, 'before' => '0.31.1', 'fixed_in' => '0.31.1', 'text' => ['en' => 'Files could be read.', 'bs' => 'Datoteke su se mogle čitati.']];
}

/** Puts the file into the folder, as a person with a file manager does. */
function placeList(array $list): void
{
    File::ensureDirectoryExists(storage_path('releases'));
    file_put_contents(storage_path('releases/versions.json'), $list[0]);
    file_put_contents(storage_path('releases/versions.json.sig'), $list[1]);
}

function offerList(array $list): void
{
    Http::fake([LIST_URL => Http::response($list[0]), LIST_URL.'.sig' => Http::response($list[1])]);
}

it('S-1876 asks nobody until an administrator switches it on, and says nothing about the installation then', function () {
    offerList(versionList());
    $this->artisan('projektrack:update:look')->assertSuccessful();
    Http::assertNothingSent();

    $admin = updateOperator();
    $this->actingAs($admin)->get('/admin/updates')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('admin/Updates')->where('version', '0.31.0')->where('look.on', false)->where('look.possible', true)->where('versions', []));

    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])->post('/admin/updates/look', ['on' => true])->assertRedirect();
    $this->artisan('projektrack:update:look', ['--requested' => true])->assertSuccessful();
    Http::assertSentCount(2);
    Http::assertSent(function (Request $request): bool {
        $sent = json_encode([$request->url(), $request->headers(), $request->body()]);

        return in_array($request->url(), [LIST_URL, LIST_URL.'.sig'], true) && $request->method() === 'GET' && $request->body() === ''
            && array_keys($request->headers()) === ['User-Agent', 'Host'] && $request->header('User-Agent') === ['updates']
            && ! str_contains((string) $sent, '0.31') && ! str_contains(strtolower((string) $sent), 'projekt') && ! str_contains((string) $sent, 'localhost');
    });

    // Off again, and nothing is asked any more.
    $this->actingAs($admin)->post('/admin/updates/look', ['on' => false])->assertRedirect();
    $this->artisan('projektrack:update:look');
    Http::assertSentCount(2);
    $this->assertDatabaseHas('audit_log', ['action' => 'update.look_switched', 'actor_id' => $admin->id]);
});

it('S-1876 asks nobody while no address is set, also when it is on', function () {
    Http::fake();
    config(['release.list_url' => '']);
    app(VersionList::class)->switch(true);
    $this->artisan('projektrack:update:look')->assertSuccessful();
    Http::assertNothingSent();
    config(['release.list_url' => 'http://updates.example.com/versions.json']);
    $this->artisan('projektrack:update:look')->assertSuccessful();
    Http::assertNothingSent();
});

it('S-1876 shows a new version with its day and its notes in my language', function () {
    offerList(versionList());
    app(VersionList::class)->switch(true);
    $this->artisan('projektrack:update:look')->assertSuccessful();

    $versions = null;
    $this->actingAs(updateOperator('bs'))->get('/admin/updates')->assertInertia(function (AssertableInertia $page) use (&$versions) {
        $page->where('versions', function ($shown) use (&$versions): bool {
            $versions = collect($shown)->all();

            return true;
        })->where('look.problem', null);
    });
    expect($versions)->toHaveCount(1)->and($versions[0]['version'])->toBe('0.31.1')->and($versions[0]['day'])->toBe('2027-02-01')
        ->and($versions[0]['html'])->toContain('Popravke');
    // Text from outside stays text.
    $this->actingAs(updateOperator('en'))->get('/admin/updates')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('versions.0.html', fn (string $html): bool => str_contains($html, 'Repairs') && ! str_contains($html, '<script>')));
});

it('S-1876 makes a hole in my version critical and tells the administrators of the operator once', function () {
    placeList(versionList(['notices' => [hole(), hole('low', 'PT-2027-02'), [...hole('critical', 'PT-2026-09'), 'before' => '0.30.0'], [...hole('high', 'PT-2027-03'), 'from' => '0.31.1', 'before' => '0.31.2']]]));
    $admin = updateOperator();
    $other = User::factory()->create();
    $gone = updateOperator();
    $gone->forceFill(['deactivated_at' => now()])->save();

    $this->artisan('projektrack:update:look')->assertSuccessful();
    $this->artisan('projektrack:update:look')->assertSuccessful();
    Notification::assertSentToTimes($admin, SecurityNotice::class, 1);
    Notification::assertNotSentTo([$other, $gone], SecurityNotice::class);
    // The mail tells the notice, never which version runs here.
    Notification::assertSentTo($admin, SecurityNotice::class, fn (SecurityNotice $notice): bool => $notice->arguments() === ['number' => 'PT-2027-01', 'version' => '0.31.1']);
    // The system check runs within a minute, so the banner does not wait for the night.
    expect(Cache::get(Doctor::REQUESTED_KEY))->toBeTrue();

    $findings = collect(app(UpdateFindings::class)->findings())->map(fn (Finding $f): array => $f->toArray());
    expect($findings->where('check', 'security_notice')->values()->all())->toBe([
        ['check' => 'security_notice', 'severity' => 'critical', 'ok' => false, 'detail' => 'PT-2027-01'],
        ['check' => 'security_notice', 'severity' => 'warning', 'ok' => false, 'detail' => 'PT-2027-02'],
    ]);
    $this->actingAs($admin)->get('/admin/updates')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('notices', 2)->where('notices.0.number', 'PT-2027-01')->where('notices.0.text', 'Files could be read.')->where('notices.0.fixedIn', '0.31.1'));

    // Repaired: nothing is critical any more.
    config(['app.version' => '0.31.2']);
    expect(collect(app(UpdateFindings::class)->findings())->where('ok', false)->where('check', 'security_notice'))->toBeEmpty();
});

it('S-1876 lets nobody but administrators of the operator learn version or notice', function () {
    placeList(versionList(['notices' => [hole()]]));
    $admin = updateOperator();
    $this->actingAs(User::factory()->create())->get('/admin/updates')->assertForbidden();

    $operator = Tenant::factory()->create();
    config(['doctor.operator_tenant' => $operator->slug]);
    $this->actingAs($admin)->get('/admin/updates')->assertNotFound();
    $this->actingAs($admin)->post('/admin/updates/look', ['on' => true])->assertNotFound();
    $this->actingAs($admin)->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page->where('doctorAlerts', null));
    $this->artisan('projektrack:update:look')->assertSuccessful();
    Notification::assertNotSentTo($admin, SecurityNotice::class);
});

it('S-1876 does not use a file that is changed, signed by another key, or older than the one seen before', function (Closure $list, string $problem) {
    placeList(versionList());
    expect(app(VersionList::class)->read()['problem'])->toBeNull();

    placeList($list());
    $read = app(VersionList::class)->read();
    expect($read['problem'])->toBe($problem)->and($read['list'])->toBeNull();
    $this->actingAs(updateOperator())->get('/admin/updates')->assertInertia(fn (AssertableInertia $page) => $page->where('look.problem', $problem)->where('versions', []));
})->with([
    'changed' => [fn (): array => [str_replace('0.31.1', '0.31.2', versionList()[0]), versionList()[1]], 'unsigned'],
    'another key' => [fn (): array => versionList([], sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())), 'unsigned'],
    'no signature' => [fn (): array => [versionList()[0], ''], 'unsigned'],
    'older' => [fn (): array => versionList(['made_at' => '2027-01-31T10:00:00Z']), 'old'],
    'signed, but another kind of file' => [fn (): array => versionList(['kind' => 'other']), 'broken'],
    'signed, with a version that is none' => [fn (): array => versionList(['versions' => [['version' => '../x', 'day' => '2027-02-01']]]), 'broken'],
]);

it('S-1876 keeps the good file when what it is sent is not genuine or older', function () {
    app(VersionList::class)->switch(true);
    placeList(versionList());
    app(VersionList::class)->read();
    offerList(versionList(['made_at' => '2026-12-01T10:00:00Z']));
    $this->artisan('projektrack:update:look');
    expect(app(VersionList::class)->read()['list'])->not->toBeNull()->and(app(VersionList::class)->state()['problem'])->toBe('old');
});

it('S-1876 reads a file put into the folder by hand in the same way', function () {
    Http::fake();
    placeList(versionList());
    $this->actingAs(updateOperator())->get('/admin/updates')->assertInertia(fn (AssertableInertia $page) => $page->where('look.on', false)->where('versions.0.version', '0.31.1'));
    Http::assertNothingSent();
});

it('S-1876 says since when it knows nothing new after 14 days, and does not say that all is well', function () {
    config(['app.version' => '0.31.1']);
    $this->travelTo('2027-02-02 09:00:00');
    app(VersionList::class)->switch(true);
    offerList(versionList());
    $this->artisan('projektrack:update:look');
    $page = fn (?string $since, bool $well) => $this->flushSession()->actingAs(updateOperator())->get('/admin/updates')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('look.silentSince', $since)->where('look.well', $well));
    $page(null, true);

    Http::swap(new Factory);
    Http::fake(['*' => Http::response('', 500)]);
    $this->travelTo('2027-02-10 09:00:00');
    $this->artisan('projektrack:update:look');
    $page(null, true);
    $this->travelTo('2027-02-17 09:00:00');
    $this->artisan('projektrack:update:look');
    $page('2027-02-01T10:00:00+00:00', false);
    expect(collect(app(UpdateFindings::class)->findings())->where('check', 'security_notice')->where('ok', true))->toBeEmpty()
        // The system check says it too: nobody opens the page to find that out.
        ->and(collect(app(UpdateFindings::class)->findings())->firstWhere('check', 'version_list')?->ok)->toBeFalse();
    app(VersionList::class)->switch(false);
    expect(collect(app(UpdateFindings::class)->findings())->where('check', 'version_list'))->toBeEmpty();
});

it('S-1876 does not say that all is well while the same old list is served again and again', function () {
    config(['app.version' => '0.31.1']);
    $this->travelTo('2027-02-02 09:00:00');
    app(VersionList::class)->switch(true);
    offerList(versionList());
    $this->artisan('projektrack:update:look');
    $well = fn (): bool => collect(app(UpdateFindings::class)->findings())->where('check', 'security_notice')->where('ok', true)->isNotEmpty();
    expect($well())->toBeTrue();

    $this->travelTo('2027-02-17 09:00:00');
    $this->artisan('projektrack:update:look');
    expect(app(VersionList::class)->state()['problem'])->toBeNull()->and($well())->toBeFalse();
    $this->actingAs(updateOperator())->get('/admin/updates')->assertInertia(fn (AssertableInertia $page) => $page->where('look.well', false)->where('look.silentSince', '2027-02-01T10:00:00+00:00'));

    // The maker signed it afresh, with nothing new in it.
    Http::swap(new Factory);
    offerList(versionList(['made_at' => '2027-02-16T10:00:00Z']));
    $this->artisan('projektrack:update:look');
    expect($well())->toBeTrue();
});

it('S-1876 stops an answer that is larger than a list can be, while it comes in', function () {
    app(VersionList::class)->switch(true);
    [$json, $signature] = versionList();
    $unpacks = null;
    Http::fake(function (Request $request, array $options) use ($json, $signature, &$sent, &$unpacks) {
        $unpacks = $options['decode_content'] ?? true;
        ($options['progress'] ?? fn () => null)(0, $sent, 0, 0);

        return Http::response(str_ends_with($request->url(), '.sig') ? $signature : $json);
    });
    $sent = 2_097_153;
    $this->artisan('projektrack:update:look')->assertSuccessful();
    expect(app(VersionList::class)->read()['list'])->toBeNull()->and(app(VersionList::class)->state()['problem'])->toBe('silent');
    $sent = 1000;
    $this->artisan('projektrack:update:look')->assertSuccessful();
    // A small answer that grows when it is unpacked is not unpacked.
    expect(app(VersionList::class)->read()['list'])->not->toBeNull()->and($unpacks)->toBeFalse();
});

it('S-1876 never says that all is well when it knows nothing', function () {
    $this->actingAs(updateOperator())->get('/admin/updates')->assertInertia(fn (AssertableInertia $page) => $page->where('look.well', false)->where('look.knownAt', null));
});

it('S-1876 names the command of the Docker stack instead of the update on the page', function () {
    config(['release.stack' => 'docker']);
    $this->actingAs(updateOperator())->get('/admin/updates')->assertInertia(fn (AssertableInertia $page) => $page->where('docker', true));
});

it('S-1876 makes and signs the list with the script of the release, and the program reads it', function () {
    $key = $this->dir.'/key.pem';
    Process::run(['openssl', 'genpkey', '-algorithm', 'ed25519', '-out', $key])->throw();
    $der = Process::run(['openssl', 'pkey', '-in', $key, '-pubout', '-outform', 'DER'])->throw()->output();
    file_put_contents($this->dir.'/source.json', (string) json_encode(['versions' => [['version' => '0.31.1', 'day' => '2027-02-01']], 'notices' => [hole()]]));
    mkdir($this->dir.'/notes/0.31', 0700, true);
    file_put_contents($this->dir.'/notes/0.31/en.md', '# Notes of 0.31');

    $bash = PHP_OS_FAMILY === 'Windows' ? 'C:/Program Files/Git/bin/bash.exe' : 'bash';
    $made = Process::path(base_path())->env(['NOTES' => $this->dir.'/notes'])->run([$bash, 'deploy/release/version-list.sh', $key, $this->dir.'/releases', $this->dir.'/source.json']);
    expect($made->successful())->toBeTrue($made->errorOutput());

    config(['release.public_keys' => [base64_encode(substr($der, -32))]]);
    $read = app(VersionList::class)->read();
    expect($read['problem'])->toBeNull()->and($read['list']['versions'][0]['notes']['en'])->toBe('# Notes of 0.31')->and($read['list']['notices'][0]['number'])->toBe('PT-2027-01');

    // Mistakes in the source stop the script, and nothing is signed.
    File::deleteDirectory($this->dir.'/releases');
    foreach ([['versions' => [['version' => '0.31', 'day' => '2027-02-01']]], ['versions' => [], 'notices' => [[...hole(), 'severity' => 'huge']]]] as $wrong) {
        file_put_contents($this->dir.'/source.json', (string) json_encode($wrong));
        expect(Process::path(base_path())->env(['NOTES' => $this->dir.'/notes'])->run([$bash, 'deploy/release/version-list.sh', $key, $this->dir.'/releases', $this->dir.'/source.json'])->successful())->toBeFalse()
            ->and(is_file($this->dir.'/releases/versions.json.sig'))->toBeFalse();
    }
})->skip(fn (): bool => PHP_OS_FAMILY === 'Windows' && ! is_file('C:/Program Files/Git/bin/bash.exe'), 'needs bash');
