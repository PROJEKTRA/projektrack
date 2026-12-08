<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Audit\AuditAnchor;
use App\Audit\AuditLog;
use App\Backup\BackupFile;
use App\Backup\Backups;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Projects\Domain\WorkPackage;

/*
 * Backups on plain hosting (part of S-0927 and S-0928).
 */

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/ptk-backup-'.bin2hex(random_bytes(6));
    mkdir($this->dir.'/app', 0700, true);
    mkdir($this->dir.'/framework', 0700, true);
    $this->app->useStoragePath($this->dir);
    $this->keys = BackupFile::generateKeys();
});

afterEach(fn () => File::deleteDirectory($this->dir));

function emptyInstallation(): void
{
    DB::table('work_packages')->update(['parent_id' => null]);
    foreach (array_reverse(app(Backups::class)->tables()) as $table) {
        DB::table($table)->delete();
    }
}

it('reads back exactly what was written, only with the key', function (int $size) {
    $plain = $size === 0 ? '' : random_bytes($size);
    file_put_contents($this->dir.'/a', $plain);
    BackupFile::encrypt($this->dir.'/a', $this->dir.'/b', $this->keys['public']);
    BackupFile::decrypt($this->dir.'/b', $this->dir.'/c', $this->keys['secret']);
    expect(file_get_contents($this->dir.'/c'))->toBe($plain);
    if ($size > 100) {
        expect(str_contains((string) file_get_contents($this->dir.'/b'), substr($plain, 0, 64)))->toBeFalse();
    }
    expect(fn () => BackupFile::decrypt($this->dir.'/b', $this->dir.'/d', BackupFile::generateKeys()['secret']))->toThrow(RuntimeException::class, 'does not fit');
})->with([0, 1, 65535, 65536, 65537, 200000]);

it('notices changed and cut off files', function () {
    file_put_contents($this->dir.'/a', random_bytes(150000));
    BackupFile::encrypt($this->dir.'/a', $this->dir.'/b', $this->keys['public']);
    $bytes = (string) file_get_contents($this->dir.'/b');
    file_put_contents($this->dir.'/cut', substr($bytes, 0, 8 + 80 + 24 + 65553));
    $bytes[70000] = chr(ord($bytes[70000]) ^ 1);
    file_put_contents($this->dir.'/changed', $bytes);
    file_put_contents($this->dir.'/other', 'no backup');
    foreach (['cut', 'changed', 'other'] as $i => $name) {
        expect(fn () => BackupFile::decrypt("{$this->dir}/{$name}", "{$this->dir}/out{$i}", $this->keys['secret']))->toThrow(RuntimeException::class);
    }
});

it('restores every table and file into an empty installation', function () {
    config(['backup.public_key' => $this->keys['public'], 'backup.signing_key' => $this->keys['signing']]);
    $this->artisan('migrate');
    app()['env'] = 'testing';
    $this->artisan('projektrack:demo', ['tenant' => $this->tenant->slug])->assertSuccessful();
    $first = WorkPackage::withoutGlobalScopes()->firstOrFail();
    DB::table('work_packages')->where('id', '!=', $first->id)->where('project_id', $first->project_id)->update(['parent_id' => $first->id]);
    file_put_contents($this->dir.'/app/stored', 'content');
    // A mail in the queue when the backup is made: its job is not in the backup (BL-036).
    $invoice = DB::table('invoices')->first(['id', 'tenant_id']);
    DB::table('invoice_deliveries')->insert(['id' => strtolower((string) Str::ulid()), 'tenant_id' => $invoice->tenant_id, 'invoice_id' => $invoice->id, 'recipient' => 'buyer@example.test', 'status' => 'queued', 'sent_by' => DB::table('users')->where('tenant_id', $invoice->tenant_id)->value('id'), 'created_at' => now(), 'updated_at' => now()]);
    $count = fn (): array => collect(Schema::getTableListing(null, false))->reject(fn (string $t): bool => in_array($t, ['migrations', 'sqlite_sequence', 'jobs', 'cache', 'sessions', 'cache_locks', 'job_batches', 'failed_jobs', 'password_reset_tokens'], true))->mapWithKeys(fn (string $t): array => [$t => [DB::table($t)->count(), md5((string) json_encode(DB::table($t)->get()->sortBy(fn ($r): string => (string) json_encode($r))->values()))]])->sortKeys()->all();
    $before = $count();
    unset($before['audit_log'], $before['audit_chain_heads']);

    $this->artisan('projektrack:backup')->assertSuccessful();
    $file = (glob($this->dir.'/backups/*.ptkbak') ?: [])[0];
    // Work after the backup moves the anchors on; the restored log ends before that.
    foreach (range(1, 3) as $i) {
        app(AuditLog::class)->record('test.after_backup');
    }
    expect(str_contains((string) file_get_contents($file), 'example.test'))->toBeFalse();
    file_put_contents($this->dir.'/key', $this->keys['secret']);
    $this->artisan('projektrack:restore', ['file' => $file, '--key-file' => $this->dir.'/key', '--verify-key' => $this->keys['verify']])->expectsOutputToContain('has data')->assertFailed();

    emptyInstallation();
    unlink($this->dir.'/app/stored');
    $this->artisan('projektrack:restore', ['file' => $file, '--key-file' => $this->dir.'/key', '--verify-key' => $this->keys['verify']])
        ->expectsOutputToContain('1 mail')
        ->assertSuccessful();
    $this->artisan('projektrack:audit:verify')->expectsOutputToContain('intact')->assertSuccessful();
    // The Invoices module marks its own mails and records it in the tenant's log (L-6).
    $marked = DB::table('audit_log')->where('action', 'invoices.deliveries_failed_by_restore')->get(['tenant_id', 'context']);
    expect($marked)->toHaveCount(1)
        ->and($marked[0]->tenant_id)->toBe($invoice->tenant_id)
        ->and(json_decode((string) $marked[0]->context, true)['count'] ?? null)->toBe(1)
        ->and((string) file_get_contents(app_path('Backup/Backups.php')))->not->toContain('invoice_deliveries');
    expect(DB::table('invoice_deliveries')->pluck('status')->all())->toBe(['failed'])
        ->and(json_decode((string) DB::table('audit_log')->where('action', 'backup.restored')->value('context'), true)['signed'] ?? null)->toBeTrue();
    $after = array_intersect_key($count(), $before);
    foreach (['users', 'api_tokens', 'shared_links', 'invoice_deliveries'] as $changed) {
        expect($after[$changed][0])->toBe($before[$changed][0]);
        unset($after[$changed], $before[$changed]);
    }
    expect($after)->toBe($before)->and(glob($this->dir.'/framework/backup-*'))->toBe([])->and(file_get_contents($this->dir.'/app/stored'))->toBe('content');
})->skip(fn (): bool => DB::connection()->getDriverName() !== 'sqlite', 'deletes inside the test transaction; other databases are covered by hand');

// BL-036: proof of origin. The signing key is on the server, the verify key is kept
// off it with the secret key; a backup from anywhere else is refused.
it('signs a backup and refuses one that is not signed by the installation', function () {
    file_put_contents($this->dir.'/a', random_bytes(150000));
    BackupFile::encrypt($this->dir.'/a', $this->dir.'/signed', $this->keys['public'], $this->keys['signing']);
    BackupFile::decrypt($this->dir.'/signed', $this->dir.'/ok', $this->keys['secret'], $this->keys['verify']);
    expect(file_get_contents($this->dir.'/ok'))->toBe(file_get_contents($this->dir.'/a'));

    // Anyone with the public key can write a backup, but only the installation can sign it.
    BackupFile::encrypt($this->dir.'/a', $this->dir.'/forged', $this->keys['public'], BackupFile::generateKeys()['signing']);
    BackupFile::encrypt($this->dir.'/a', $this->dir.'/unsigned', $this->keys['public']);
    $bytes = (string) file_get_contents($this->dir.'/signed');
    $bytes[strlen($bytes) - 1] = chr(ord($bytes[strlen($bytes) - 1]) ^ 1);
    file_put_contents($this->dir.'/changed-signature', $bytes);
    file_put_contents($this->dir.'/appended', file_get_contents($this->dir.'/signed').'x');
    $refused = [
        'forged' => [$this->keys['verify'], 'does not fit'],
        'unsigned' => [$this->keys['verify'], 'not signed'],
        'changed-signature' => [$this->keys['verify'], 'does not fit'],
        'appended' => [$this->keys['verify'], 'does not fit'],
        'signed' => [null, 'verify key'],
    ];
    foreach ($refused as $name => [$verify, $reason]) {
        expect(fn () => BackupFile::decrypt("{$this->dir}/{$name}", "{$this->dir}/out-{$name}", $this->keys['secret'], $verify))->toThrow(RuntimeException::class, $reason);
    }
});

// L-4: the bytes that were verified are the bytes that are decrypted, also when
// the file changes on disk between the two.
it('decrypts exactly the bytes whose signature it checked', function () {
    file_put_contents($this->dir.'/p1', str_repeat('a', 70000));
    file_put_contents($this->dir.'/p2', str_repeat('b', 70000));
    BackupFile::encrypt($this->dir.'/p1', $this->dir.'/good', $this->keys['public'], $this->keys['signing']);
    BackupFile::encrypt($this->dir.'/p2', $this->dir.'/evil', $this->keys['public'], BackupFile::generateKeys()['signing']);
    expect(filesize($this->dir.'/good'))->toBe(filesize($this->dir.'/evil'));
    SwappingBackup::$first = (string) file_get_contents($this->dir.'/good');
    SwappingBackup::$then = (string) file_get_contents($this->dir.'/evil');
    stream_wrapper_register('ptkswap', SwappingBackup::class);

    try {
        BackupFile::decrypt('ptkswap://backup', $this->dir.'/out', $this->keys['secret'], $this->keys['verify']);
        expect(file_get_contents($this->dir.'/out'))->toBe(str_repeat('a', 70000));
    } catch (RuntimeException) {
        // Refused is safe as well; what never happens is the other content.
        expect(is_file($this->dir.'/out') ? file_get_contents($this->dir.'/out') : '')->not->toContain('b');
    } finally {
        stream_wrapper_unregister('ptkswap');
    }
    expect(glob($this->dir.'/ptkbak*'))->toBe([]);
});

/** A file that changes once it was read to the end (the window between check and use). */
final class SwappingBackup
{
    public static string $first = '';

    public static string $then = '';

    /** @var resource|null */
    public $context;

    private string $data = '';

    private int $position = 0;

    private bool $readToEnd = false;

    public function stream_open(string $path, string $mode): bool
    {
        $this->data = self::$first;

        return true;
    }

    public function stream_read(int $count): string
    {
        $part = substr($this->data, $this->position, $count);
        $this->position += strlen($part);
        if ($this->position >= strlen($this->data)) {
            $this->readToEnd = true;
        }

        return $part;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen($this->data);
    }

    public function stream_tell(): int
    {
        return $this->position;
    }

    public function stream_seek(int $offset, int $whence = SEEK_SET): bool
    {
        if ($this->readToEnd) {
            $this->data = self::$then;
        }
        $this->position = $whence === SEEK_SET ? $offset : ($whence === SEEK_CUR ? $this->position + $offset : strlen($this->data) + $offset);

        return true;
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return ['size' => strlen(self::$first), 'mode' => 0100600];
    }

    /** @return array<string, int> */
    public function url_stat(string $path, int $flags): array
    {
        return ['size' => strlen(self::$first), 'mode' => 0100600];
    }
}

it('asks for the verify key on restore, or for --unsigned', function () {
    config(['backup.public_key' => $this->keys['public'], 'backup.signing_key' => '']);
    $this->artisan('projektrack:backup')->expectsOutputToContain('not signed')->assertSuccessful();
    $file = (glob($this->dir.'/backups/*.ptkbak') ?: [])[0];
    file_put_contents($this->dir.'/key', $this->keys['secret']);
    emptyInstallation();

    $this->artisan('projektrack:restore', ['file' => $file, '--key-file' => $this->dir.'/key'])->expectsOutputToContain('--verify-key')->assertFailed();
    $this->artisan('projektrack:restore', ['file' => $file, '--key-file' => $this->dir.'/key', '--verify-key' => $this->keys['verify']])->expectsOutputToContain('not signed')->assertFailed();
    // An installation that signs takes an unsigned backup only when told twice.
    config(['backup.signing_key' => $this->keys['signing']]);
    $this->artisan('projektrack:restore', ['file' => $file, '--key-file' => $this->dir.'/key', '--unsigned' => true])->expectsOutputToContain('--accept-unsigned')->assertFailed();
    expect(DB::table('tenants')->count())->toBe(0);
})->skip(fn (): bool => DB::connection()->getDriverName() === 'pgsql', 'not on PostgreSQL; the Docker tools do that');

it('reports a restore as done when an audit anchor could not be removed', function () {
    config(['backup.public_key' => $this->keys['public']]);
    $this->artisan('migrate');
    app(AuditLog::class)->record('test.before_backup');
    $this->artisan('projektrack:backup')->assertSuccessful();
    $file = (glob($this->dir.'/backups/*.ptkbak') ?: [])[0];
    file_put_contents($this->dir.'/key', $this->keys['secret']);
    emptyInstallation();
    // An anchor held open on Windows or owned by someone else stays.
    $anchor = app(AuditAnchor::class)->path($this->tenant->id);
    File::partialMock()->shouldReceive('delete')->with($anchor)->andReturnFalse();
    File::shouldReceive('delete')->passthru();

    config(['backup.signing_key' => $this->keys['signing']]);
    $this->artisan('projektrack:restore', ['file' => $file, '--key-file' => $this->dir.'/key', '--unsigned' => true, '--accept-unsigned' => true])
        ->expectsOutputToContain('without a signature check')
        ->expectsOutputToContain('by hand')
        ->expectsOutputToContain('Restored.')
        ->assertSuccessful();
    expect(is_file($anchor))->toBeTrue()->and(DB::table('tenants')->count())->toBe(1)
        ->and(json_decode((string) DB::table('audit_log')->where('action', 'backup.restored')->value('context'), true)['signed'] ?? null)->toBeFalse();
})->skip(fn (): bool => DB::connection()->getDriverName() !== 'sqlite', 'deletes inside the test transaction; other databases are covered by hand');

it('refuses a backup of another version and keeps the newest backup', function () {
    $file = app(Backups::class)->create($this->keys['public']);
    DB::table('migrations')->insert(['migration' => '2099_01_01_000000_new', 'batch' => 99]);
    emptyInstallation();
    expect(fn () => app(Backups::class)->restore($file, $this->keys['secret']))->toThrow(RuntimeException::class, 'another version');
    touch($file, time() - 40 * 86400);
    expect(app(Backups::class)->prune(14))->toBe(0);
    file_put_contents($this->dir.'/backups/backup-29990101-000000.ptkbak', 'x');
    expect(app(Backups::class)->prune(14))->toBe(1);
})->skip(fn (): bool => DB::connection()->getDriverName() === 'pgsql', 'not on PostgreSQL; the Docker tools do that');

it('does nothing without a key', function () {
    config(['backup.public_key' => '']);
    $this->artisan('projektrack:backup')->assertFailed();
    expect(User::query()->count())->toBe(0)->and(is_dir($this->dir.'/backups'))->toBeFalse();
});
