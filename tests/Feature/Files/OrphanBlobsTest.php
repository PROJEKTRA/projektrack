<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Files\OrphanBlobs;
use App\Models\StoredFile;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Storage;

/*
 * BL-011: a blob without a record (a crash between writing and saving) is found and, on request, deleted.
 */

function blobAt(string $key, int $ageHours): void
{
    Storage::disk('local')->put($key, 'x');
    touch(Storage::disk('local')->path($key), time() - $ageHours * 3600);
}

function keptFile(): void
{
    foreach (['k1', 'k2', 'k3'] as $name) {
        $file = StoredFile::query()->create(['disk' => 'local', 'storage_key' => "tenants/t/2026/12/{$name}", 'original_name' => 'a.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 1, 'sha256' => str_repeat('a', 64), 'scan_status' => 'skipped', 'context' => 'attachments']);
        blobAt($file->storage_key, 72);
    }
}

beforeEach(function () {
    Storage::fake('local');
});

it('finds only old blobs of the upload folder that have no record', function () {
    $known = StoredFile::query()->create(['disk' => 'local', 'storage_key' => 'tenants/t/2026/12/known', 'original_name' => 'a.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 1, 'sha256' => str_repeat('a', 64), 'scan_status' => 'skipped', 'context' => 'attachments']);
    blobAt($known->storage_key, 72);
    blobAt('tenants/t/2026/12/lost', 72);
    blobAt('tenants/t/2026/12/fresh', 1);
    blobAt('invoices/t/original', 72);

    expect(app(OrphanBlobs::class)->find())->toBe(['tenants/t/2026/12/lost']);
});

it('deletes the orphans only when asked', function () {
    keptFile();
    blobAt('tenants/t/2026/12/lost', 72);
    blobAt('tenants/t/2026/12/lost2', 72);

    $found = app(OrphanBlobs::class);
    $found->find();
    expect(Storage::disk('local')->exists('tenants/t/2026/12/lost'))->toBeTrue();

    $this->artisan('projektrack:files:orphans')->expectsOutputToContain('2 file(s) without a record')->assertSuccessful();
    expect(Storage::disk('local')->exists('tenants/t/2026/12/lost'))->toBeTrue();

    $this->artisan('projektrack:files:orphans --delete')->expectsOutputToContain('2 file(s) deleted')->assertSuccessful();
    expect(Storage::disk('local')->exists('tenants/t/2026/12/lost'))->toBeFalse();
});

it('finds the record of another company, so its file is never taken for an orphan', function () {
    $other = Tenant::factory()->create();
    app(TenantContext::class)->run($other, fn () => StoredFile::query()->create(['disk' => 'local', 'storage_key' => 'tenants/o/2026/12/theirs', 'original_name' => 'b.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 1, 'sha256' => str_repeat('b', 64), 'scan_status' => 'skipped', 'context' => 'attachments']));
    blobAt('tenants/o/2026/12/theirs', 72);

    expect(app(OrphanBlobs::class)->find())->toBe([]);
});

it('lists the files it would delete, so the operator can read them first', function () {
    blobAt('tenants/t/2026/12/lost', 72);

    $this->artisan('projektrack:files:orphans')->expectsOutputToContain('tenants/t/2026/12/lost')->assertSuccessful();
});

it('refuses to delete when most files have no record, as the database may be an old or a wrong one', function () {
    blobAt('tenants/t/2026/12/lost', 72);

    $this->artisan('projektrack:files:orphans --delete')->assertFailed();
    expect(Storage::disk('local')->exists('tenants/t/2026/12/lost'))->toBeTrue();

    $this->artisan('projektrack:files:orphans --delete --force')->assertSuccessful();
    expect(Storage::disk('local')->exists('tenants/t/2026/12/lost'))->toBeFalse();
});
