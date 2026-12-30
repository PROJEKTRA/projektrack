<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Audit\AuditAnchor;
use App\Audit\AuditLog;
use App\Audit\ChainVerifier;
use App\Backup\BackupFile;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use App\Update\Snapshot;
use App\Update\WorkSince;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * S-1878: the snapshot of the whole database. It drops tables, so it works on
 * a database of its own here, never on the one of the tests. The same with
 * sample data on MySQL and MariaDB: tests/update/snapshot.sh.
 */

beforeEach(function () {
    $this->folder = str_replace('\\', '/', sys_get_temp_dir()).'/snapshot-'.bin2hex(random_bytes(6));
    mkdir($this->folder.'/storage/framework', 0700, true);
    $this->before = DB::getDefaultConnection();
    // One migrated database for all tests of this file; each takes a copy.
    $template = sys_get_temp_dir().'/snapshot-'.getmypid().'.sqlite';
    $made = is_file($template);
    touch($template);
    copy($template, $this->folder.'/data.sqlite');
    config(['database.connections.own' => ['driver' => 'sqlite', 'database' => $this->folder.'/data.sqlite', 'prefix' => '', 'foreign_key_constraints' => true, 'synchronous' => 'off', 'mask_bindings_in_exception_messages' => config('database.connections.sqlite.mask_bindings_in_exception_messages')], 'audit.anchors' => $this->folder.'/anchors']);
    DB::setDefaultConnection('own');
    $this->app->useStoragePath($this->folder.'/storage');
    if (! $made) {
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        copy($this->folder.'/data.sqlite', $template);
        register_shutdown_function(fn () => @unlink($template));
    }
    $tenant = Tenant::query()->first() ?? Tenant::factory()->create();
    app(TenantContext::class)->run($tenant, function () {
        User::factory()->count(3)->create();
        foreach (range(1, 5) as $i) {
            app(AuditLog::class)->record('test.entry', null, ['i' => $i, 'text' => "Zürich čć \u{1F600}"]);
        }
    });
    DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => 1, 'created_at' => 1]);
    DB::table('cache')->insert(['key' => 'k', 'value' => 'v', 'expiration' => 9_999_999_999]);
    $this->tenant = $tenant;
});

afterEach(function () {
    DB::purge('own');
    DB::setDefaultConnection($this->before);
    File::deleteDirectory($this->folder);
});

/** @return array<string, mixed> every table: how it is made and what is in it */
function wholeDatabase(): array
{
    $all = [];
    foreach (DB::table('sqlite_master')->whereNotNull('sql')->orderBy('name')->get(['name', 'tbl_name', 'type', 'sql']) as $row) {
        $all[$row->type.' '.$row->name] = $row->sql;
        if ($row->type === 'table' && $row->name !== 'cache') {
            $all['rows '.$row->name] = DB::table($row->name)->get()->map(fn (object $r): string => (string) json_encode($r))->sort()->values()->all();
        }
    }

    return $all;
}

it('S-1878 writes the data of all companies, for the owner of the files only, and reads it back', function () {
    $kept = app(Snapshot::class)->make('one');
    $file = app(Snapshot::class)->file('one');
    expect($file)->toBe(Snapshot::folder().'/one.ptkbak')->and(is_file($file))->toBeTrue()
        ->and($kept['core:updates.kept.audit'])->toStartWith(DB::table('audit_log')->count().' / ')->and($kept)->toHaveKeys(['invoices:kept.numbers', 'invoices:kept.documents', 'timesheets:kept.approved'])
        // Nothing readable outside the encrypted file, and nothing left over.
        ->and(str_contains((string) file_get_contents($file), 'test.entry'))->toBeFalse()
        ->and(glob($this->folder.'/storage/framework/backup-*', GLOB_ONLYDIR))->toBe([])
        ->and(glob(Snapshot::folder().'/*'))->toHaveCount(2);
    if (PHP_OS_FAMILY !== 'Windows') {
        expect(fileperms($file) & 0777)->toBe(0600)->and(fileperms(app(Snapshot::class)->keyFile('one')) & 0777)->toBe(0600)->and(fileperms(Snapshot::folder()) & 0777)->toBe(0700);
    }
});

it('S-1878 makes the tables anew and fills them, whatever the new version did to them', function () {
    $before = wholeDatabase();
    $anchors = app(AuditAnchor::class)->all();
    $kept = app(Snapshot::class)->make('one');
    app(TenantContext::class)->run($this->tenant, fn () => app(AuditLog::class)->record('test.new_version'));

    Schema::table('users', fn ($table) => $table->renameColumn('name', 'full_name'));
    Schema::create('brand_new', fn ($table) => $table->id());
    Schema::drop('audit_log');
    DB::table('migrations')->insert(['migration' => '2099_01_01_000000_more', 'batch' => 9]);
    DB::table('jobs')->delete();

    expect(app(Snapshot::class)->putBack('one'))->toBe($kept)->and(wholeDatabase())->toEqual($before)
        // The numbering of ids goes on where it stood.
        ->and(DB::table('jobs')->insertGetId(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => 1, 'created_at' => 1]))->toBe(2)
        ->and(DB::table('cache')->count())->toBe(0);
    // The chain of the audit log holds, also against the anchor outside the database: at once, not only after the next entry.
    expect($anchors)->toHaveKey($this->tenant->id)->and(app(AuditAnchor::class)->all())->toBe($anchors);
    app(TenantContext::class)->run($this->tenant, fn () => app(AuditLog::class)->record('test.after'));
    expect(app(ChainVerifier::class)->verify($this->tenant->id)->intact)->toBeTrue();
});

it('S-1878 goes back from any state it was stopped in, also without a table', function () {
    $before = wholeDatabase();
    app(Snapshot::class)->make('one');
    DB::statement('PRAGMA foreign_keys = OFF');
    foreach (Schema::getTableListing(null, false) as $table) {
        if ($table !== 'sqlite_sequence') {
            Schema::drop($table);
        }
    }
    app(Snapshot::class)->putBack('one');
    app(Snapshot::class)->putBack('one');
    expect(wholeDatabase())->toEqual($before);
});

it('S-1878 says when something is not as before, and keeps the snapshot', function () {
    app(Snapshot::class)->make('one');
    // Another key: the file cannot be read, and no table was touched.
    $key = app(Snapshot::class)->keyFile('one');
    $right = file_get_contents($key);
    file_put_contents($key, BackupFile::generateKeys()['secret']);
    $entries = DB::table('audit_log')->count();
    expect(fn () => app(Snapshot::class)->putBack('one'))->toThrow(RuntimeException::class)->and(DB::table('audit_log')->count())->toBe($entries);

    // A row that changes on its way in is found.
    file_put_contents($key, $right);
    $once = true;
    DB::listen(function ($query) use (&$once): void {
        if ($once && str_starts_with($query->sql, 'insert into "users"')) {
            $once = false;
            DB::table('users')->limit(1)->update(['name' => 'Somebody else']);
        }
    });
    expect(fn () => app(Snapshot::class)->putBack('one'))->toThrow(RuntimeException::class, 'users is not as it was')
        ->and(is_file(app(Snapshot::class)->file('one')))->toBeTrue();
});

it('S-1878 opens nothing again that was closed since, and knows what was given since', function () {
    // Two companies: each learns of its own only.
    $other = Tenant::factory()->create();
    $people = app(TenantContext::class)->run($this->tenant, fn () => ['closed' => User::factory()->create(), 'stolen' => User::factory()->create(), 'deleted' => User::factory()->create(), 'same' => User::factory()->create()]);
    app(TenantContext::class)->run($other, fn () => app(AuditLog::class)->record('test.entry'));
    $quote = function (Tenant $tenant, string $number): void {
        DB::statement('PRAGMA foreign_keys = OFF');
        DB::table('quotes')->insert(['id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'number' => $number, 'title' => 'x', 'company_id' => 'x', 'currency' => 'EUR', 'created_by' => 'x']);
    };
    $quote($this->tenant, 'P-1');
    $token = ['id' => (string) Str::ulid(), 'tenant_id' => $this->tenant->id, 'tokenable_type' => 'users', 'tokenable_id' => $people['same']->id, 'name' => 'x', 'token' => str_repeat('a', 64), 'abilities' => '[]', 'expires_at' => now()->addYear()];
    DB::table('api_tokens')->insert($token);
    DB::table('invitation_tokens')->insert(['tenant_id' => $this->tenant->id, 'email' => 'new@example.test', 'token' => 'x']);
    app(Snapshot::class)->make('one');
    $entries = DB::table('audit_log')->where('tenant_id', $this->tenant->id)->max('seq');

    $quote($this->tenant, 'P-2');
    $quote($other, 'P-1');
    DB::table('users')->where('id', $people['closed']->id)->update(['deactivated_at' => '2027-01-02 10:00:00']);
    DB::table('users')->where('id', $people['stolen']->id)->update(['password' => Hash::make('the new one'), 'session_version' => 2]);
    // The same password with a better hash is no change.
    DB::table('users')->where('id', $people['same']->id)->update(['password' => 'another hash']);
    DB::table('users')->where('id', $people['deleted']->id)->delete();
    DB::table('api_tokens')->delete();
    app(TenantContext::class)->run($this->tenant, fn () => app(AuditLog::class)->record('test.since'));
    app(TenantContext::class)->run($this->tenant, fn () => app(AuditLog::class)->record('test.since'));
    $last = DB::table('audit_log')->where('tenant_id', $this->tenant->id)->orderByDesc('seq')->first();
    // A table that the new version changed is named, and the rest goes on.
    Schema::drop('delivery_notes');

    app(Snapshot::class)->putBack('one', worked: true);
    // Ended in the middle and begun again: what it read first counts.
    app(Snapshot::class)->putBack('one', worked: true);
    $row = fn (string $who): object => DB::table('users')->where('id', $people[$who]->id)->first();
    expect($row('closed')->deactivated_at)->toBe('2027-01-02 10:00:00')->and($row('deleted')->deactivated_at)->not->toBeNull()
        ->and(Hash::check('the new one', $row('stolen')->password))->toBeTrue()->and((bool) $row('stolen')->must_change_password)->toBeTrue()
        ->and($row('same')->password)->toBe($people['same']->password)->and((bool) $row('same')->must_change_password)->toBeFalse()
        ->and(DB::table('api_tokens')->where('expires_at', '>', now())->count())->toBe(0)->and(DB::table('invitation_tokens')->count())->toBe(0);

    $since = WorkSince::kept(app(Snapshot::class)->sinceFile('one'));
    expect(WorkSince::of($since, $this->tenant->id))->toBe(['numbers' => ['quotes' => ['P-2']], 'entries_gone' => 2, 'last_seq' => $entries + 2, 'last_hash' => $last->hash, 'accounts_closed' => 2, 'passwords_changed' => 1, 'unread' => ['delivery_notes']])
        ->and(WorkSince::of($since, $other->id))->toMatchArray(['numbers' => ['quotes' => ['P-1']], 'entries_gone' => 0, 'accounts_closed' => 0])
        ->and(str_contains((string) file_get_contents(app(Snapshot::class)->sinceFile('one')), 'P-2'))->toBeFalse();
    app(Snapshot::class)->forget('one');
    expect(glob(Snapshot::folder().'/*'))->toBe([]);
});

it('S-1878 names no value of a row when the data cannot be put back', function () {
    expect(array_filter(config('database.connections'), fn (array $c): bool => ($c['mask_bindings_in_exception_messages'] ?? null) !== true))->toBe([]);
    DB::unprepared("CREATE TRIGGER full BEFORE INSERT ON users BEGIN SELECT RAISE(ABORT, 'the disk is full'); END");
    app(Snapshot::class)->make('one');
    $user = User::query()->withoutGlobalScopes()->firstOrFail();
    try {
        app(Snapshot::class)->putBack('one');
    } catch (QueryException $e) {
        expect($e->getMessage())->toContain('the disk is full')->not->toContain($user->email)->not->toContain($user->password);

        return;
    }
    $this->fail('It was put back.');
});

it('S-1878 sends nothing twice when people have worked since', function () {
    DB::table('users')->update(['remember_token' => 'abc']);
    app(Snapshot::class)->make('one');
    app(Snapshot::class)->putBack('one');
    expect(DB::table('jobs')->count())->toBe(1);
    app(Snapshot::class)->putBack('one', worked: true);
    expect(DB::table('jobs')->count())->toBe(0)->and(DB::table('users')->whereNotNull('remember_token')->count())->toBe(0);
});

it('S-1878 takes no other name than one of its own', fn () => expect(fn () => app(Snapshot::class)->file('../x'))->toThrow(RuntimeException::class));
