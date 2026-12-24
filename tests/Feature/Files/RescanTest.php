<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Files\FileStore;
use App\Files\MalwareScan;
use App\Files\Rescan;
use App\Models\AuditEntry;
use App\Models\StoredFile;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
 * BL-010: files stored before the virus scan was on are scanned afterwards; an infected one is locked.
 */

/** A scanner whose n-th connection answers with the n-th reply. */
function scannerWithReplies(string ...$replies): MalwareScan
{
    return new MalwareScan('unix:///fake', 5, function () use (&$replies) {
        [$ours, $theirs] = stream_socket_pair(PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        fwrite($theirs, (string) array_shift($replies));
        stream_socket_shutdown($theirs, STREAM_SHUT_WR);
        $GLOBALS['clamdPeers'][] = $theirs;

        return $ours;
    });
}

function unscannedFile(string $name, string $status = 'skipped'): StoredFile
{
    Storage::disk('local')->put("tenants/t/2026/12/{$name}", 'bytes of '.$name);

    return StoredFile::query()->create(['disk' => 'local', 'storage_key' => "tenants/t/2026/12/{$name}", 'original_name' => "{$name}.pdf", 'mime_type' => 'application/pdf', 'size_bytes' => 10, 'sha256' => hash('sha256', 'bytes of '.$name), 'scan_status' => $status, 'context' => 'attachments', 'uploaded_by' => User::factory()->create()->id]);
}

beforeEach(fn () => Storage::fake('local'));

it('marks the files it finds clean or infected and leaves the ones that are scanned already', function () {
    $clean = unscannedFile('clean');
    $bad = unscannedFile('bad');
    $done = unscannedFile('done', 'clean');
    app()->instance(MalwareScan::class, scannerWithReplies("stream: OK\0", "stream: Win.Test.EICAR_HDB-1 FOUND\0"));

    $result = app(Rescan::class)->run(100);

    expect($result)->toBe(['clean' => 1, 'infected' => 1, 'missing' => 0, 'unscanned' => 0])
        ->and($clean->refresh()->scan_status)->toBe('clean')
        ->and($bad->refresh()->scan_status)->toBe('infected')
        ->and($done->refresh()->scan_status)->toBe('clean')
        ->and(AuditEntry::query()->where('action', 'files.infected')->count())->toBe(1);
});

it('goes on after one file that gets no answer while the scanner is alive, and does not try it again', function () {
    $poison = unscannedFile('poison');
    $next = unscannedFile('next');
    // No answer for the first file, then PING and the EICAR test of the probe answer, then the second file is clean.
    app()->instance(MalwareScan::class, scannerWithReplies('', "PONG\0", "stream: Win.Test.EICAR_HDB-1 FOUND\0", "stream: OK\0"));

    $result = app(Rescan::class)->run(100);

    expect($result)->toBe(['clean' => 1, 'infected' => 0, 'missing' => 0, 'unscanned' => 1])
        ->and($poison->refresh()->scan_status)->toBe('unscanned')
        ->and($next->refresh()->scan_status)->toBe('clean');
});

it('asks the probe once in a run, however many files get no answer', function () {
    unscannedFile('a');
    unscannedFile('b');
    unscannedFile('c');
    // One probe (PING, EICAR) after the first file; the later files reuse its result and the scanner has no more replies for another one.
    app()->instance(MalwareScan::class, scannerWithReplies('', "PONG\0", "stream: Win.Test.EICAR_HDB-1 FOUND\0", '', ''));

    expect(app(Rescan::class)->run(100))->toBe(['clean' => 0, 'infected' => 0, 'missing' => 0, 'unscanned' => 3])
        ->and(StoredFile::query()->where('scan_status', 'unscanned')->count())->toBe(3);
});

it('stops at its time budget, leaves the rest for the next run and always takes the first file', function () {
    config(['uploads.scan_budget' => 1]);
    unscannedFile('a');
    unscannedFile('b');
    unscannedFile('c');
    // A slow scanner: every scan takes longer than the budget of a run.
    app()->instance(MalwareScan::class, new MalwareScan('unix:///fake', 5, function () {
        usleep(1_100_000);
        [$ours, $theirs] = stream_socket_pair(PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        fwrite($theirs, "stream: OK\0");
        stream_socket_shutdown($theirs, STREAM_SHUT_WR);
        $GLOBALS['clamdPeers'][] = $theirs;

        return $ours;
    }));

    expect(app(Rescan::class)->run(100)['clean'])->toBe(1)
        ->and(StoredFile::query()->where('scan_status', 'skipped')->count())->toBe(2);

    // The next run goes on with the files that were left.
    expect(app(Rescan::class)->run(100)['clean'])->toBe(1)
        ->and(StoredFile::query()->where('scan_status', 'skipped')->count())->toBe(1);
});

it('writes how many files stay unscanned for good', function () {
    unscannedFile('old', 'unscanned');
    unscannedFile('older', 'unscanned');
    unscannedFile('fine', 'clean');
    app()->instance(MalwareScan::class, scannerWithReplies());

    $this->artisan('projektrack:files:rescan')->expectsOutputToContain('2 file(s) stay unscanned')->assertSuccessful();
});

// A timeout that happens once: the daemon answers its probe, so the file is the problem; it stays unscanned, is not tried again and is counted by the command.
it('leaves a file unscanned after one timeout while the probe passes, does not retry it and counts it', function () {
    $slow = unscannedFile('slow');
    // No reply for the file (a timeout), then PING and the EICAR test of the probe answer.
    app()->instance(MalwareScan::class, scannerWithReplies('', "PONG\0", "stream: Win.Test.EICAR_HDB-1 FOUND\0"));

    $this->artisan('projektrack:files:rescan')->expectsOutputToContain('1 file(s) stay unscanned')->assertSuccessful();

    expect($slow->refresh()->scan_status)->toBe('unscanned');

    // The next run has no reply to give and does not ask for the file again.
    app()->instance(MalwareScan::class, scannerWithReplies());
    expect(app(Rescan::class)->run(100))->toBe(['clean' => 0, 'infected' => 0, 'missing' => 0, 'unscanned' => 0])
        ->and($slow->refresh()->scan_status)->toBe('unscanned');
});

it('stops without a change when the scanner cannot be reached, and counts a missing blob', function () {
    $first = unscannedFile('first');
    $gone = unscannedFile('gone');
    Storage::disk('local')->delete($gone->storage_key);
    app()->instance(MalwareScan::class, scannerWithReplies(''));

    expect(fn () => app(Rescan::class)->run(100))->toThrow(RuntimeException::class)
        ->and($first->refresh()->scan_status)->toBe('skipped');
});

it('marks a file the scanner cannot judge as unscanned and goes on with the next one', function () {
    $big = unscannedFile('big');
    $next = unscannedFile('next');
    app()->instance(MalwareScan::class, scannerWithReplies("stream: INSTREAM size limit exceeded. ERROR\0", "stream: OK\0"));

    $result = app(Rescan::class)->run(100);

    expect($result)->toBe(['clean' => 1, 'infected' => 0, 'missing' => 0, 'unscanned' => 1])
        ->and($big->refresh()->scan_status)->toBe('unscanned')
        ->and($next->refresh()->scan_status)->toBe('clean');

    // Not tried again in the next run.
    app()->instance(MalwareScan::class, scannerWithReplies());
    expect(app(Rescan::class)->run(100))->toBe(['clean' => 0, 'infected' => 0, 'missing' => 0, 'unscanned' => 0]);
});

it('goes on to the later companies when one file cannot be judged', function () {
    $big = unscannedFile('big');
    app()->instance(MalwareScan::class, scannerWithReplies("stream: INSTREAM size limit exceeded. ERROR\0"));

    $this->artisan('projektrack:files:rescan')->assertSuccessful();

    expect($big->refresh()->scan_status)->toBe('unscanned');
});

it('counts a blob that is gone and goes on', function () {
    $gone = unscannedFile('gone');
    Storage::disk('local')->delete($gone->storage_key);
    app()->instance(MalwareScan::class, scannerWithReplies());

    expect(app(Rescan::class)->run(100))->toBe(['clean' => 0, 'infected' => 0, 'missing' => 1, 'unscanned' => 0])
        ->and($gone->refresh()->scan_status)->toBe('missing');
});

it('does not hand out an infected file', function () {
    $bad = unscannedFile('bad', 'infected');
    $store = app(FileStore::class);

    expect($store->canRead($bad, User::query()->findOrFail($bad->uploaded_by)))->toBeFalse()
        ->and(fn () => $store->download($bad, false))->toThrow(HttpException::class);
});

it('refuses to run without a scanner', function () {
    $this->artisan('projektrack:files:rescan')->expectsOutputToContain('UPLOAD_CLAMD')->assertFailed();
});

// VS-04: a locked file can be unlocked, but only by a clean verdict of today.
it('lists locked files without their names and unlocks one only when the scanner now finds it clean', function () {
    $bad = unscannedFile('secret-name', 'infected');

    app()->instance(MalwareScan::class, scannerWithReplies("stream: Win.Test.EICAR_HDB-1 FOUND\0"));
    $this->artisan('projektrack:files:locked', ['--release' => $bad->id])->expectsOutputToContain('stays locked')->assertFailed();
    expect($bad->refresh()->scan_status)->toBe('infected')->and(AuditEntry::query()->where('action', 'files.released')->count())->toBe(0);

    $this->artisan('projektrack:files:locked')->expectsOutputToContain($bad->id)->doesntExpectOutputToContain('secret-name')->assertSuccessful();

    // A daemon that calls everything clean, the test virus too, unlocks nothing.
    app()->instance(MalwareScan::class, scannerWithReplies("stream: OK\0", "PONG\0", "stream: OK\0"));
    $this->artisan('projektrack:files:locked', ['--release' => $bad->id])->expectsOutputToContain('stays locked')->assertFailed();
    expect($bad->refresh()->scan_status)->toBe('infected');

    app()->instance(MalwareScan::class, scannerWithReplies("stream: OK\0", "PONG\0", "stream: Win.Test.EICAR_HDB-1 FOUND\0"));
    $this->artisan('projektrack:files:locked', ['--release' => $bad->id])->assertSuccessful();
    expect($bad->refresh()->scan_status)->toBe('clean')->and(AuditEntry::query()->where('action', 'files.released')->count())->toBe(1);
});

it('unlocks nothing without a scanner and knows no file that is not locked', function () {
    $bad = unscannedFile('bad', 'infected');
    $clean = unscannedFile('clean', 'clean');

    $this->artisan('projektrack:files:locked', ['--release' => $bad->id])->expectsOutputToContain('UPLOAD_CLAMD')->assertFailed();
    app()->instance(MalwareScan::class, scannerWithReplies("stream: OK\0"));
    $this->artisan('projektrack:files:locked', ['--release' => $clean->id])->expectsOutputToContain('No locked file')->assertFailed();
    expect($bad->refresh()->scan_status)->toBe('infected');
});

// The bytes on the disk are not the bytes that were locked: a clean verdict says nothing about them.
it('unlocks nothing when the stored content changed, and keeps the other company as it is', function () {
    $bad = unscannedFile('bad', 'infected');
    Storage::disk('local')->put($bad->storage_key, 'other bytes');
    app()->instance(MalwareScan::class, scannerWithReplies("stream: OK\0", "PONG\0", "stream: Win.Test.EICAR_HDB-1 FOUND\0"));
    $this->artisan('projektrack:files:locked', ['--release' => $bad->id])->expectsOutputToContain('stays locked')->assertFailed();
    expect($bad->refresh()->scan_status)->toBe('infected');

    $mine = unscannedFile('mine', 'infected');
    $first = $this->tenant;
    $second = Tenant::factory()->create();
    $theirs = app(TenantContext::class)->run($second, fn (): StoredFile => unscannedFile('theirs', 'infected'));
    app()->instance(MalwareScan::class, scannerWithReplies("stream: OK\0", "PONG\0", "stream: Win.Test.EICAR_HDB-1 FOUND\0"));
    $this->artisan('projektrack:files:locked', ['--release' => $theirs->id])->assertSuccessful();

    expect(DB::table('files')->where('id', $mine->id)->value('scan_status'))->toBe('infected')
        ->and(DB::table('files')->where('id', $theirs->id)->value('scan_status'))->toBe('clean')
        ->and(DB::table('audit_log')->where('action', 'files.released')->pluck('tenant_id')->all())->toBe([$second->id])
        ->and($second->id)->not->toBe($first->id);
});
