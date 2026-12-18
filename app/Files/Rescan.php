<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Files;

use App\Audit\AuditLog;
use App\Models\StoredFile;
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
     * @return array{clean: int, infected: int, missing: int, unscanned: int}
     *
     * @throws RuntimeException when the scanner gives no answer: nothing after it is touched
     */
    public function run(int $limit): array
    {
        $result = ['clean' => 0, 'infected' => 0, 'missing' => 0, 'unscanned' => 0];

        foreach (StoredFile::query()->where('scan_status', 'skipped')->orderBy('id')->limit($limit)->get() as $file) {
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
                if ($refused->reason === 'error' || ($refused->reason === 'unavailable' && $this->scanner->probe() === null)) {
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
