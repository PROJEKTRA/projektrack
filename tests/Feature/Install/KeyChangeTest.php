<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Audit\AuditLog;
use App\Audit\ChainKeys;
use App\Audit\ChainVerifier;
use App\Audit\VerificationResult;
use App\Auth\KnownDevice;
use App\Backup\Backups;
use App\Installation\KeyChange;
use App\Models\AuditEntry;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/*
 * S-1881: a new APP_KEY, and every encrypted value written anew with it.
 */

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/key-'.bin2hex(random_bytes(6));
    foreach (['app', 'framework', 'logs'] as $folder) {
        mkdir("{$this->dir}/site/{$folder}", 0700, true);
    }
    app()->useStoragePath($this->dir.'/site');
    app()->useEnvironmentPath($this->dir);
    app()->loadEnvironmentFrom('.env');
    $this->old = config()->string('app.key');
    file_put_contents($this->dir.'/.env', "APP_NAME=App\nAPP_KEY={$this->old}\nDB_PASSWORD=\"a # b\"\n");
    // An environment file of the test itself names no earlier key.
    config(['app.previous_keys' => []]);
});

afterEach(function () {
    File::deleteDirectory($this->dir);
});

function kcEnv(string $name): ?string
{
    return Dotenv\Dotenv::parse((string) file_get_contents(test()->dir.'/.env'))[$name] ?? null;
}

/** Opens with this key alone. */
function kcOpens(string $key, string $value): bool
{
    try {
        new Encrypter((string) base64_decode(substr($key, 7), true), config()->string('app.cipher'))->decryptString($value);

        return true;
    } catch (DecryptException) {
        return false;
    }
}

/** A person with a second factor, and a secret setting as JSON. */
function kcValues(): User
{
    $user = User::factory()->withTwoFactor()->create();
    $user->forceFill(['two_factor_secret' => encrypt('SECRETSECRET')])->save();
    DB::table('settings')->insert(['id' => strtolower((string) Str::ulid()), 'tenant_id' => $user->tenant_id, 'scope_type' => 'tenant', 'scope_id' => $user->tenant_id, 'key' => 'test.secret', 'value' => json_encode(Crypt::encryptString('hidden')), 'created_at' => now(), 'updated_at' => now()]);

    return $user;
}

function kcSetting(): string
{
    return (string) json_decode((string) DB::table('settings')->where('key', 'test.secret')->value('value'), true);
}

it('puts a new key into the environment file, keeps the old one, and writes every value anew (S-1881)', function () {
    $user = kcValues();
    DB::table('settings')->where('key', 'test.secret')->update(['updated_at' => '2026-01-02 03:04:05']);

    $this->artisan('projektrack:key:rotate')->expectsOutputToContain('APP_PREVIOUS_KEYS')->assertSuccessful();

    $new = (string) kcEnv('APP_KEY');
    expect($new)->toMatch('#^base64:[A-Za-z0-9+/]{43}=$#')->not->toBe($this->old)
        ->and(kcEnv('APP_PREVIOUS_KEYS'))->toBe($this->old)
        ->and(kcEnv('DB_PASSWORD'))->toBe('a # b')
        ->and(glob($this->dir.'/{,.}*.new', GLOB_BRACE))->toBe([])
        ->and(is_file($this->dir.'/site/app/key-change'))->toBeFalse();

    $stored = (string) DB::table('users')->where('id', $user->id)->value('two_factor_secret');
    expect(kcOpens($new, $stored))->toBeTrue()->and(kcOpens($this->old, $stored))->toBeFalse()
        ->and(decrypt($stored))->toBe('SECRETSECRET')
        ->and($user->fresh()?->recoveryCodes())->not->toBe([])
        ->and(kcOpens($new, kcSetting()))->toBeTrue()->and(Crypt::decryptString(kcSetting()))->toBe('hidden')
        // Nobody changed the setting: its day stays.
        ->and((string) DB::table('settings')->where('key', 'test.secret')->value('updated_at'))->toStartWith('2026-01-02');

    // A second time: both earlier keys stay, in their order.
    $this->artisan('projektrack:key:rotate')->assertSuccessful();
    expect(kcEnv('APP_PREVIOUS_KEYS'))->toBe($new.','.$this->old)
        ->and(decrypt((string) DB::table('users')->where('id', $user->id)->value('two_factor_secret')))->toBe('SECRETSECRET');
});

it('goes on after it was stopped, without one more key, and every value can be read at any time (S-1881)', function () {
    $user = kcValues();
    expect(app(KeyChange::class)->begin())->toBeTrue();
    $new = (string) kcEnv('APP_KEY');
    // Stopped here: the values are still those of the old key.
    $stored = (string) DB::table('users')->where('id', $user->id)->value('two_factor_secret');
    expect(kcOpens($this->old, $stored))->toBeTrue()->and(decrypt($stored))->toBe('SECRETSECRET');

    $this->artisan('projektrack:key:rotate')->expectsOutputToContain('goes on')->assertSuccessful();

    expect(kcEnv('APP_KEY'))->toBe($new)->and(kcOpens($new, (string) DB::table('users')->where('id', $user->id)->value('two_factor_secret')))->toBeTrue();
    // The next one makes a key again.
    $this->artisan('projektrack:key:rotate')->assertSuccessful();
    expect(kcEnv('APP_KEY'))->not->toBe($new);
});

it('makes a key when the run before ended before there was one (S-1881)', function () {
    file_put_contents($this->dir.'/site/app/key-change', substr(hash('sha256', 'projektrack.key-change|'.$this->old), 0, 16));

    $this->artisan('projektrack:key:rotate')->assertSuccessful();
    expect(kcEnv('APP_KEY'))->not->toBe($this->old);
});

it('writes only the values anew after the key was changed by hand (S-1881)', function () {
    $user = kcValues();
    $new = 'base64:'.base64_encode(random_bytes(32));
    config(['app.key' => $new, 'app.previous_keys' => [$this->old]]);
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstance('encrypter');
    $before = file_get_contents($this->dir.'/.env');

    $this->artisan('projektrack:key:rotate --values-only')->doesntExpectOutputToContain('Values written anew: 0')->assertSuccessful();

    expect(file_get_contents($this->dir.'/.env'))->toBe($before)
        ->and(kcOpens($new, (string) DB::table('users')->where('id', $user->id)->value('two_factor_secret')))->toBeTrue()
        ->and(AuditEntry::query()->where('action', 'core.key_changed')->sole()->contextData())->toEqual(['new_key' => false, 'signed_out' => false]);
    $this->artisan('projektrack:key:rotate --values-only')->expectsOutputToContain('Values written anew: 0')->assertSuccessful();
});

it('refuses when the key does not come from the environment file (S-1881)', function () {
    file_put_contents($this->dir.'/.env', "APP_NAME=App\n");

    $this->artisan('projektrack:key:rotate')->expectsOutputToContain('--values-only')->assertFailed();

    expect(file_get_contents($this->dir.'/.env'))->toBe("APP_NAME=App\n")->and(config('app.key'))->toBe($this->old)
        ->and(is_file($this->dir.'/site/app/key-change'))->toBeFalse();
});

it('leaves a value no key opens, and names its table and number (S-1881)', function () {
    kcValues();
    $foreign = new Encrypter(random_bytes(32), config()->string('app.cipher'))->encryptString('lost');
    DB::table('settings')->where('key', 'test.secret')->update(['value' => json_encode($foreign)]);

    $this->artisan('projektrack:key:rotate')->expectsOutputToContain('No key opens 1 values in the table settings')->doesntExpectOutputToContain($foreign)->assertSuccessful();

    expect(kcSetting())->toBe($foreign);
});

it('reaches every encrypted field of every module (S-1881)', function () {
    $fields = ['users' => ['two_factor_secret', 'two_factor_recovery_codes'], 'settings' => ['value']];
    foreach (File::allFiles(array_filter([app_path(), base_path('modules'), base_path('ee/modules')], is_dir(...))) as $file) {
        $path = str_replace('\\', '/', $file->getPathname());
        if ($file->getExtension() !== 'php' || str_contains($path, '/tests/') || preg_match('/^namespace (.+);$/m', $file->getContents(), $space) !== 1 || ! str_contains($file->getContents(), 'encrypted')) {
            continue;
        }
        $class = $space[1].'\\'.$file->getBasename('.php');
        if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            continue;
        }
        $model = new $class;
        foreach ($model->getCasts() as $column => $cast) {
            if (is_string($cast) && str_starts_with($cast, 'encrypted')) {
                $fields[$model->getTable()][] = $column;
            }
        }
    }
    foreach (Schema::getTableListing(schemaQualified: false) as $table) {
        foreach (Schema::getColumnListing($table) as $column) {
            if (str_ends_with($column, '_enc')) {
                $fields[$table][] = $column;
            }
        }
    }
    expect(count($fields))->toBeGreaterThan(12);

    $change = app(KeyChange::class);
    $tables = app(Backups::class)->tables();
    $missed = [];
    foreach ($fields as $table => $columns) {
        foreach ($columns as $column) {
            if (! in_array($table, $tables, true) || $change->idOf($table) === null || ! in_array($column, $change->columns($table), true)) {
                $missed[] = "{$table}.{$column}";
            }
        }
    }
    expect($missed)->toBe([]);
});

it('checks the audit log of before with the old key (S-1881)', function () {
    app(AuditLog::class)->record('test.before', null, ['a' => 1]);
    $this->artisan('projektrack:key:rotate')->assertSuccessful();
    app(AuditLog::class)->record('test.after', null, ['a' => 2]);
    app()->forgetInstance(ChainVerifier::class);

    $this->artisan('projektrack:audit:verify')->assertSuccessful();
    $keys = AuditEntry::query()->whereIn('action', ['test.before', 'test.after'])->pluck('key_id')->unique();
    expect($keys)->toHaveCount(2);
});

it('takes an entry of the audit log under an earlier key only for a day after the change (S-1881)', function () {
    $this->travelTo('2027-03-01 08:00:00');
    $audit = app(AuditLog::class);
    $audit->record('test.before', null, []);
    $this->artisan('projektrack:key:rotate')->assertSuccessful();
    $new = [config('app.key'), config('app.previous_keys')];
    // Under the key of before: what is there afterwards is whole, only written with it.
    $under = function (string $action) use ($new): void {
        foreach ([[$this->old, []], $new] as $turn => [$key, $earlier]) {
            config(['app.key' => $key, 'app.previous_keys' => $earlier]);
            foreach ([ChainKeys::class, AuditLog::class, ChainVerifier::class] as $known) {
                app()->forgetInstance($known);
            }
            if ($turn === 0) {
                app(AuditLog::class)->record($action, null, []);
            }
        }
    };
    $verify = fn (): array => (array) app(ChainVerifier::class)->verify($this->tenant->id);

    // Somebody was just saving when the key changed.
    $this->travelTo('2027-03-01 08:05:00');
    $under('test.meanwhile');
    app(AuditLog::class)->record('test.after', null, []);
    expect($verify())->toMatchArray(['intact' => true, 'problem' => null]);

    // Days later nobody writes with it any more, but who knows it.
    $this->travelTo('2027-03-03 08:00:00');
    app(AuditLog::class)->record('test.later', null, []);
    $under('test.forged');
    $forged = (int) AuditEntry::query()->where('action', 'test.forged')->value('seq');
    expect(AuditEntry::query()->whereIn('action', ['test.before', 'test.forged'])->pluck('key_id')->unique())->toHaveCount(1)
        ->and($verify())->toMatchArray(['intact' => false, 'problem' => VerificationResult::CHANGED, 'brokenAtSeq' => $forged]);
});

it('does not take an earlier time for an excuse in an entry under an earlier key (S-1881)', function () {
    $this->travelTo('2027-03-01 08:00:00');
    app(AuditLog::class)->record('test.before', null, []);
    $this->artisan('projektrack:key:rotate')->assertSuccessful();
    $new = [config('app.key'), config('app.previous_keys')];
    $this->travelTo('2027-03-03 08:00:00');
    app(AuditLog::class)->record('test.later', null, []);
    config(['app.key' => $this->old, 'app.previous_keys' => []]);
    app()->forgetInstance(ChainKeys::class);
    app()->forgetInstance(AuditLog::class);
    $this->travelTo('2027-03-01 08:05:00');
    app(AuditLog::class)->record('test.forged', null, []);
    config(['app.key' => $new[0], 'app.previous_keys' => $new[1]]);
    app()->forgetInstance(ChainKeys::class);

    expect(app(ChainVerifier::class)->verify($this->tenant->id)->problem)->toBe(VerificationResult::CHANGED);
});

it('names failed jobs that the old key still opens (S-1881)', function () {
    $failed = fn (string $command) => DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => json_encode(['displayName' => 'x', 'data' => ['commandName' => 'x', 'command' => $command]]), 'exception' => 'x', 'failed_at' => now()]);
    $failed(encrypt('Dear Amra'));
    $failed(encrypt('Dear Emir'));
    $failed('O:8:"stdClass":0:{}');

    $this->artisan('projektrack:key:rotate')->expectsOutputToContain('Failed jobs that the old key still opens: 2.')->doesntExpectOutputToContain('Amra')->assertSuccessful();
    // Those of now are in order.
    DB::table('failed_jobs')->delete();
    $failed(encrypt('Dear Selma'));
    $this->artisan('projektrack:key:rotate --values-only')->doesntExpectOutputToContain('Failed jobs')->assertSuccessful();
});

it('lets workers that run on begin anew also when the key was changed by hand (S-1881)', function () {
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => [$this->old]]);
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstance('encrypter');
    $this->artisan('projektrack:key:rotate --values-only')->assertSuccessful();
    expect(Cache::get('illuminate:queue:restart'))->not->toBeNull();
});

it('signs everybody out and ends open links when it is asked to (S-1881)', function () {
    config(['session.driver' => 'database']);
    $user = kcValues();
    $user->forceFill(['remember_token' => 'remember'])->save();
    $version = $user->session_version;
    DB::table('sessions')->insert(['id' => 'one', 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->getTimestamp()]);

    $this->artisan('projektrack:key:rotate')->assertSuccessful();
    expect($user->fresh()?->session_version)->toBe($version)->and(DB::table('sessions')->where('id', 'one')->exists())->toBeTrue();

    $this->artisan('projektrack:key:rotate --values-only --sign-out')->assertSuccessful();
    expect($user->fresh()?->session_version)->toBe($version + 1)->and($user->fresh()?->remember_token)->toBeNull()
        ->and(DB::table('sessions')->count())->toBe(0)->and(DB::table('password_reset_tokens')->count())->toBe(0)->and(DB::table('invitation_tokens')->count())->toBe(0);
});

it('takes no link and no known device made with an earlier key (S-1881)', function () {
    $user = User::factory()->create();
    $device = Crypt::encryptString((string) json_encode(['user' => $user->id, 'version' => $user->session_version, 'device' => 'forged']));
    $link = URL::temporarySignedRoute('files.download', now()->addMinutes(5), ['file' => strtolower((string) Str::ulid())]);
    $asks = fn (string $url): bool => URL::hasValidSignature(Request::create($url));
    $knows = function () use ($device, $user): ?string {
        app()->instance('request', Request::create('/', cookies: ['device' => $device]));

        return app(KnownDevice::class)->idFor($user->email);
    };
    config(['session.secure' => false]);
    expect($asks($link))->toBeTrue()->and($knows())->toBe('forged');

    app(KeyChange::class)->begin();
    expect($asks($link))->toBeFalse()->and($knows())->toBeNull();
});

it('keeps who may read the environment file (S-1881)', function () {
    chmod($this->dir.'/.env', 0640);
    $this->artisan('projektrack:key:rotate')->assertSuccessful();
    clearstatcache();
    expect(fileperms($this->dir.'/.env') & 0777)->toBe(0640);
})->skip(PHP_OS_FAMILY === 'Windows', 'Windows knows no such rights');
