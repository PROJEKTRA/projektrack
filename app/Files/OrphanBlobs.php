<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Files;

use App\Models\StoredFile;
use Illuminate\Support\Facades\Storage;

/**
 * Blobs of the upload folder without a record of any company (BL-011): a crash between writing the
 * bytes and saving the record leaves one. Only keys under tenants/ are looked at, which FileStore alone
 * writes, and only after a day, so an upload that is still being saved is never taken for an orphan.
 * After a restore from a backup, files uploaded after it have no record either: look at the list first.
 */
final class OrphanBlobs
{
    /** How many old blobs the last find() looked at. */
    public int $seen = 0;

    /** @return list<string> keys on the upload disk with no record */
    public function find(): array
    {
        $disk = Storage::disk(config()->string('uploads.disk', 'local'));
        $old = now()->subDay()->getTimestamp();
        $keys = array_values(array_filter($disk->allFiles('tenants'), fn (string $key): bool => $disk->lastModified($key) < $old));
        $this->seen = count($keys);
        $orphans = array_flip($keys);

        foreach (array_chunk($keys, 500) as $chunk) {
            foreach (StoredFile::query()->withoutGlobalScopes()->whereIn('storage_key', $chunk)->get(['storage_key']) as $known) {
                unset($orphans[$known->storage_key]);
            }
        }

        return array_keys($orphans);
    }

    /**
     * More than half of the files without a record is not a crash but a database that is old, empty or the wrong one:
     * deleting then would destroy real files.
     *
     * @param  list<string>  $orphans
     */
    public function suspicious(array $orphans): bool
    {
        return $orphans !== [] && count($orphans) * 2 > $this->seen;
    }

    /** @param  list<string>  $keys */
    public function delete(array $keys): void
    {
        Storage::disk(config()->string('uploads.disk', 'local'))->delete($keys);
    }
}
