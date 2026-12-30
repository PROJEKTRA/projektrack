<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Audit\AuditAnchor;
use App\Audit\AuditLog;
use App\Audit\ChainKeys;
use App\Audit\ChainVerifier;
use App\Audit\VerificationResult;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantModule;
use App\Models\User;
use App\Tenancy\CrossTenantWrite;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\Finder;

/*
 * S-0907: tamper-evident, hash-chained audit log.
 */

function lastEntry(?string $action = null): ?AuditEntry
{
    return AuditEntry::query()->when($action, fn ($q) => $q->where('action', $action))->orderByDesc('seq')->first();
}

function fillChain(int $count): void
{
    $audit = app(AuditLog::class);
    for ($i = 0; $i < $count; $i++) {
        $audit->record('test.event', ['things', (string) $i], ['n' => $i]);
    }
}

describe('events are logged', function () {
    it('records a sign-in with tenant, actor, subject, UTC time and IP', function () {
        $user = User::factory()->create();

        $this->post('/login', ['email' => $user->email, 'password' => 'password'], ['REMOTE_ADDR' => '203.0.113.7']);

        $entry = lastEntry('auth.login');
        expect($entry)->not->toBeNull()
            ->and($entry?->tenant_id)->toBe($this->tenant->id)
            ->and($entry?->actor_type)->toBe('user')
            ->and($entry?->actor_id)->toBe($user->id)
            ->and($entry?->subject_type)->toBe('users')
            ->and($entry?->subject_id)->toBe($user->id)
            ->and($entry?->ip_address)->toBe('203.0.113.7')
            ->and($entry?->occurred_at)->toMatch('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{1,6}$/');
    });

    it('records a failed sign-in without the submitted credentials', function () {
        $user = User::factory()->create();

        $this->post('/login', ['email' => $user->email, 'password' => 'wrong-secret']);

        $entry = lastEntry('auth.login_failed');
        $row = json_encode(DB::table('audit_log')->where('id', $entry?->id)->first());

        expect($entry?->actor_type)->toBe('guest')
            ->and($entry?->subject_id)->toBe($user->id)
            ->and($row)->not->toContain('wrong-secret')->not->toContain($user->email);
    });

    it('records role changes with the acting admin', function () {
        $admin = User::factory()->withTwoFactor()->create();
        $ana = User::factory()->create();

        $this->actingAs($admin);
        app(RoleManager::class)->assign($ana, Role::query()->where('key', 'employee')->firstOrFail());

        $entry = lastEntry('roles.assigned');
        expect($entry?->actor_id)->toBe($admin->id)
            ->and($entry?->subject_id)->toBe($ana->id)
            ->and($entry?->contextData())->toHaveKey('role_id');
    });

    it('records a password change and profile changes by field name only', function () {
        $user = User::factory()->create();

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])->put('/settings/password', [
            'current_password' => 'password',
            'password' => 'a-new-Long-passphrase-42',
            'password_confirmation' => 'a-new-Long-passphrase-42',
        ]);
        $this->actingAs($user)->patch('/settings/profile', ['name' => 'Ana Test', 'email' => $user->email]);

        expect(lastEntry('auth.password_changed')?->subject_id)->toBe($user->id)
            ->and(lastEntry('users.profile_updated')?->contextData())->toBe(['fields' => ['name']])
            ->and(DB::table('audit_log')->where('context', 'like', '%Ana Test%')->exists())->toBeFalse();
    });

    it('records refused cross-tenant writes', function () {
        $foreign = Tenant::factory()->create();
        $row = new TenantModule(['module_key' => 'crm']);
        $row->setAttribute('tenant_id', $foreign->id);

        try {
            $row->save();
        } catch (CrossTenantWrite $e) {
            report($e);
        }

        expect(lastEntry('security.cross_tenant_write'))->not->toBeNull();
    });

    it('numbers entries without gaps, separately per tenant', function () {
        fillChain(3);
        $other = Tenant::factory()->create();
        app(TenantContext::class)->run($other, fn () => fillChain(2));

        $seqs = AuditEntry::query()->orderBy('seq')->pluck('seq')->all();
        $otherSeqs = DB::table('audit_log')->where('tenant_id', $other->id)->orderBy('seq')->pluck('seq')->map(fn ($s) => (int) $s)->all();

        expect($seqs)->toBe(range(1, count($seqs)))
            ->and($otherSeqs)->toBe(range(1, count($otherSeqs)));
    });
});

describe('hash chain', function () {
    it('finds a changed entry among 1,000 and reports it on the command line', function () {
        fillChain(1000);
        $target = AuditEntry::query()->where('action', 'test.event')->orderBy('seq')->skip(499)->firstOrFail();

        DB::table('audit_log')->where('id', $target->id)->update(['context' => '{"n":9999}']);

        $this->artisan('projektrack:audit:verify', ['--tenant' => $this->tenant->id])
            ->expectsOutputToContain("BROKEN at entry {$target->seq} (changed)")
            ->assertExitCode(1);

        expect(DB::table('audit_chain_heads')->where('tenant_id', $this->tenant->id)->value('broken_at_seq'))->toEqual($target->seq);
    });

    it('reports an intact chain', function () {
        fillChain(20);

        $this->artisan('projektrack:audit:verify', ['--tenant' => $this->tenant->id])
            ->expectsOutputToContain('intact')
            ->assertExitCode(0);
    });

    it('detects a removed entry, a forged hash and a cut-off tail', function (string $tamper, string $problem) {
        fillChain(10);
        $chain = fn () => DB::table('audit_log')->where('tenant_id', $this->tenant->id);
        $last = (int) $chain()->max('seq');

        match ($tamper) {
            'remove' => $chain()->where('seq', 5)->delete(),
            'tail' => $chain()->where('seq', '>', $last - 2)->delete(),
            'forge' => (function () use ($chain): void {
                $row = (array) $chain()->where('seq', 5)->first();
                $row['action'] = 'test.other';
                // A plain hash, as someone without the chain key would compute it.
                $chain()->where('id', $row['id'])->update([
                    'action' => 'test.other',
                    'hash' => hash('sha256', $row['prev_hash'].AuditLog::canonical($row)),
                ]);
            })(),
        };

        $result = app(ChainVerifier::class)->verify($this->tenant->id);

        expect($result->intact)->toBeFalse()->and($result->problem)->toBe($problem);
    })->with([
        'removed entry' => ['remove', VerificationResult::GAP],
        'hash recomputed without the key' => ['forge', VerificationResult::CHANGED],
        'cut-off tail' => ['tail', VerificationResult::HEAD],
    ]);

    it('stays intact when entries are written while the check runs (SEC-32)', function () {
        fillChain(3);
        $written = false;
        // Another request records an entry right after the scan has started.
        DB::listen(function ($query) use (&$written): void {
            if (! $written && str_contains($query->sql, 'audit_log') && str_starts_with(strtolower(ltrim($query->sql)), 'select') && str_contains($query->sql, 'order by')) {
                $written = true;
                app(AuditLog::class)->record('test.during', ['things', 'x']);
            }
        });

        $result = app(ChainVerifier::class)->verify($this->tenant->id);

        expect($written)->toBeTrue()
            ->and($result->intact)->toBeTrue()
            ->and($result->problem)->toBeNull()
            ->and(app(ChainVerifier::class)->verify($this->tenant->id)->intact)->toBeTrue();
    });

    it('detects a cut-off tail when the chain head was set back as well', function () {
        fillChain(10);
        $chain = fn () => DB::table('audit_log')->where('tenant_id', $this->tenant->id);
        // Someone with the database account alone: delete the last entries and
        // point the head at the last one that is left, which verifies.
        $keep = (int) $chain()->max('seq') - 3;
        $chain()->where('seq', '>', $keep)->delete();
        $kept = $chain()->where('seq', $keep)->first();
        DB::table('audit_chain_heads')->where('tenant_id', $this->tenant->id)->update(['last_seq' => $keep, 'last_hash' => $kept->hash]);

        $result = app(ChainVerifier::class)->verify($this->tenant->id);

        expect($result->intact)->toBeFalse()->and($result->problem)->toBe(VerificationResult::ANCHOR)->and($result->brokenAtSeq)->toBe($keep + 1);
    });

    it('still detects the cut after more entries were written', function () {
        fillChain(10);
        $chain = fn () => DB::table('audit_log')->where('tenant_id', $this->tenant->id);
        $keep = (int) $chain()->max('seq') - 3;
        $chain()->where('seq', '>', $keep)->delete();
        DB::table('audit_chain_heads')->where('tenant_id', $this->tenant->id)->update(['last_seq' => $keep, 'last_hash' => $chain()->where('seq', $keep)->value('hash')]);
        // Normal work goes on past the cut before the weekly check runs.
        fillChain(5);

        expect(app(ChainVerifier::class)->verify($this->tenant->id)->problem)->toBe(VerificationResult::ANCHOR);
    });

    it('says so when the anchors cannot be removed', function () {
        fillChain(1);
        $file = app(AuditAnchor::class)->path($this->tenant->id);
        // A file held open on Windows or owned by someone else stays, and removing the directory still reports success.
        File::partialMock()->shouldReceive('delete')->andReturnFalse();

        expect(fn () => app(AuditAnchor::class)->forgetAll())->toThrow(RuntimeException::class)
            ->and(is_file($file))->toBeTrue();
    });

    it('says when the anchor is missing or behind the newest entry', function () {
        fillChain(3);
        $file = app(AuditAnchor::class)->path($this->tenant->id);
        expect(app(ChainVerifier::class)->verify($this->tenant->id)->anchored)->toBeTrue();

        // Writing the anchor failed for the entries that followed.
        $stale = (string) file_get_contents($file);
        fillChain(2);
        file_put_contents($file, $stale);
        $behind = app(ChainVerifier::class)->verify($this->tenant->id);
        expect([$behind->intact, $behind->anchored])->toBe([true, false]);

        unlink($file);
        $this->artisan('projektrack:audit:verify', ['--tenant' => $this->tenant->id])
            ->expectsOutputToContain('anchor is missing or behind')
            ->assertExitCode(0);
    });

    it('keeps an anchor written without the key when more entries follow', function () {
        fillChain(3);
        file_put_contents(app(AuditAnchor::class)->path($this->tenant->id), json_encode(['seq' => 1, 'hash' => str_repeat('0', 64), 'key_id' => 'x', 'mac' => 'y']));
        fillChain(1);

        expect(app(ChainVerifier::class)->verify($this->tenant->id)->problem)->toBe(VerificationResult::ANCHOR);
    });

    it('keeps the entry and leaves no temporary file when the anchor cannot be written', function () {
        fillChain(1);
        $file = app(AuditAnchor::class)->path($this->tenant->id);
        $before = (int) DB::table('audit_log')->where('tenant_id', $this->tenant->id)->max('seq');
        // A directory where the anchor belongs: the write fails at the last step.
        unlink($file);
        mkdir($file);
        fillChain(1);
        rmdir($file);

        expect((int) DB::table('audit_log')->where('tenant_id', $this->tenant->id)->max('seq'))->toBe($before + 1)
            ->and(array_values(array_diff(scandir(dirname($file)) ?: [], ['.', '..', basename($file).'.lock'])))->toBe([]);
    });

    it('checks a tenant whose whole chain was deleted and names the way out', function () {
        fillChain(3);
        DB::table('audit_log')->where('tenant_id', $this->tenant->id)->delete();
        DB::table('audit_chain_heads')->where('tenant_id', $this->tenant->id)->delete();

        $this->artisan('projektrack:audit:verify')
            ->expectsOutputToContain("{$this->tenant->id}: BROKEN at entry 1 (anchor)")
            ->expectsOutputToContain('remove '.app(AuditAnchor::class)->path($this->tenant->id))
            ->assertExitCode(1);
    });

    it('finds the chain when the tenant id is typed in upper case', function () {
        fillChain(3);
        $entries = (int) DB::table('audit_log')->where('tenant_id', $this->tenant->id)->max('seq');

        $this->artisan('projektrack:audit:verify', ['--tenant' => strtoupper($this->tenant->id)])
            ->expectsOutputToContain("{$this->tenant->id}: intact, {$entries} entries.")
            ->assertExitCode(0);
    });

    it('detects an entry replaced where the anchor points', function () {
        fillChain(5);
        $chain = fn () => DB::table('audit_log')->where('tenant_id', $this->tenant->id);
        $last = (int) $chain()->max('seq');
        // The last three entries replaced by three others: a valid chain only with the key.
        $chain()->where('seq', '>', $last - 3)->delete();
        DB::table('audit_chain_heads')->where('tenant_id', $this->tenant->id)->update(['last_seq' => $last - 3, 'last_hash' => $chain()->where('seq', $last - 3)->value('hash')]);
        $anchor = app(AuditAnchor::class)->read($this->tenant->id);
        fillChain(3);

        expect($anchor['seq'] ?? null)->toBe($last)
            ->and(app(ChainVerifier::class)->verify($this->tenant->id)->problem)->toBe(VerificationResult::ANCHOR);
    });

    it('refuses an anchor that was written without the key', function () {
        fillChain(3);
        $file = app(AuditAnchor::class)->path($this->tenant->id);
        file_put_contents($file, json_encode(['seq' => 1, 'hash' => str_repeat('0', 64), 'key_id' => 'x', 'mac' => 'y']));

        expect(app(ChainVerifier::class)->verify($this->tenant->id)->problem)->toBe(VerificationResult::ANCHOR);
    });

    it('verifies a chain without an anchor, as after a restore', function () {
        fillChain(3);
        unlink(app(AuditAnchor::class)->path($this->tenant->id));

        expect(app(ChainVerifier::class)->verify($this->tenant->id)->intact)->toBeTrue();
        fillChain(1);
        expect(app(AuditAnchor::class)->read($this->tenant->id)['seq'] ?? null)->toBe((int) DB::table('audit_log')->where('tenant_id', $this->tenant->id)->max('seq'));
    });

    it('keeps the anchor of a rolled back change unwritten', function () {
        fillChain(2);
        $committed = (int) DB::table('audit_log')->where('tenant_id', $this->tenant->id)->max('seq');
        try {
            DB::transaction(function (): void {
                fillChain(1);
                throw new RuntimeException('rolled back');
            });
        } catch (RuntimeException) {
        }

        expect(app(AuditAnchor::class)->read($this->tenant->id)['seq'] ?? null)->toBe($committed)
            ->and(app(ChainVerifier::class)->verify($this->tenant->id)->intact)->toBeTrue();
    });

    it('still verifies entries written before an application key rotation', function () {
        fillChain(5);
        $old = config('app.key');

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => [$old]]);
        app()->forgetInstance(ChainKeys::class);
        app()->forgetInstance(ChainVerifier::class);
        app()->forgetScopedInstances();
        fillChain(5);

        expect(app(ChainVerifier::class)->verify($this->tenant->id)->intact)->toBeTrue()
            ->and(AuditEntry::query()->distinct()->pluck('key_id')->count())->toBe(2);
    });

    it('shows the integrity warning to auditors only', function () {
        fillChain(3);
        DB::table('audit_log')->where('tenant_id', $this->tenant->id)->where('seq', 2)->update(['action' => 'x']);
        app(ChainVerifier::class)->verify($this->tenant->id);

        $admin = User::factory()->withTwoFactor()->create();
        app(RoleManager::class)->assign($admin, Role::query()->where('key', 'admin')->firstOrFail());
        $employee = User::factory()->create();

        $this->actingAs($admin)->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('auditWarning', __('core:audit.integrity_warning', ['seq' => 2])));
        $this->actingAs($employee)->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('auditWarning', null));
    });
});

describe('append-only', function () {
    it('offers no way to change, delete or hand-write an entry', function (string $operation) {
        fillChain(1);
        $entry = lastEntry();

        match ($operation) {
            'update' => $entry?->update(['action' => 'changed']),
            'delete' => $entry?->delete(),
            'create' => AuditEntry::query()->create(['action' => 'forged']),
        };
    })->with(['update', 'delete', 'create'])->throws(LogicException::class);

    it('keeps writes to the audit tables inside the audit writer', function () {
        $offenders = [];
        foreach ((new Finder)->files()->in(base_path('app'))->name('*.php') as $file) {
            $path = str_replace('\\', '/', $file->getRelativePathname());
            if (str_starts_with($path, 'Audit/')) {
                continue;
            }

            if (preg_match("/table\\(\\s*'audit_(log|chain_heads)'\\s*\\)\\s*->\\s*(?!where\\([^;]*->\\s*value\\(|orderBy\\([^;]*->\\s*cursor\\(|where\\([^;]*->\\s*(?:first|max)\\(|distinct\\(\\)->pluck\\()/", $file->getContents()) === 1) {
                $offenders[] = $path;
            }
        }

        expect($offenders)->toBe([]);
    });
});
