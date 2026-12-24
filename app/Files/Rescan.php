<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Files;

use App\Audit\AuditLog;
use App\Models\StoredFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Scans the files of the current company that were stored before the virus scan was on (BL-010).
 * An infected file is locked, not deleted: nobody can download it or mail it, and an administrator
 * decides what happens to it.
 */
final class Rescan
{
    public function __construct(
        private readonly MalwareScan $scanner,
        private readonly AuditLog $audit,
    ) {}

    /**
     * Unlocks a locked file only when the scanner now finds it clean, for a false
     * alarm after new signatures or corrected limits (VS-04). There is no override.
     */
    public function release(StoredFile $file): bool
    {
        $bytes = Storage::disk($file->disk)->get($file->storage_key);

        // Only the bytes that were locked can be judged, not whatever is on the disk now.
        if ($bytes === null || hash('sha256', $bytes) !== $file->sha256) {
            return false;
        }

        try {
            // The probe too: a daemon that calls everything clean, the test virus included, unlocks nothing.
            if ($this->scanner->scan($bytes) !== 'clean' || $this->scanner->probe() !== null) {
                return false;
            }
        } catch (ScanRefused) {
            return false;
        }

        DB::transaction(function () use ($file): void {
            $file->update(['scan_status' => 'clean']);
            $this->audit->record('files.released', $file, ['context' => $file->context, 'mime' => $file->mime_type]);
        });

        return true;
    }

    /**
     * @return array{clean: int, infected: int, missing: int, unscanned: int}
     *
     * @throws RuntimeException when the scanner gives no answer: nothing after it is touched
     */
    public function run(int $limit): array
    {
        $result = ['clean' => 0, 'infected' => 0, 'missing' => 0, 'unscanned' => 0];
        // The files that are left wait for the next run; the first one is always taken, so a run always advances.
        $deadline = microtime(true) + config()->integer('uploads.scan_budget', 120);
        $started = false;
        // The probe is asked once per run: its answer says if the daemon works, not what is wrong with one file (null is an answer too).
        $probed = null;

        foreach (StoredFile::query()->where('scan_status', 'skipped')->orderBy('id')->limit($limit)->get() as $file) {
            if ($started && microtime(true) >= $deadline) {
                break;
            }
            $started = true;
            $bytes = Storage::disk($file->disk)->get($file->storage_key);

            if ($bytes === null) {
                $file->update(['scan_status' => 'missing']);
                $result['missing']++;

                continue;
            }

            try {
                $this->scanner->scan($bytes);
                $file->update(['scan_status' => 'clean']);
                $result['clean']++;
            } catch (ScanRefused $refused) {
                // No answer for a file while the daemon itself answers its probe: the file is the problem, so one file never stops the run for good.
                if ($refused->reason === 'error' || ($refused->reason === 'unavailable' && ($probed ??= [$this->scanner->probe()])[0] === null)) {
                    // This one file only: it is not tried again, and the files after it are scanned.
                    $file->update(['scan_status' => 'unscanned']);
                    $result['unscanned']++;

                    continue;
                }

                if ($refused->reason !== 'infected') {
                    throw new RuntimeException('The virus scanner could not judge a file.', previous: $refused);
                }

                $file->update(['scan_status' => 'infected']);
                // Type only; never the file name.
                $this->audit->record('files.infected', $file, ['context' => $file->context, 'mime' => $file->mime_type]);
                $result['infected']++;
            }
        }

        return $result;
    }
}
