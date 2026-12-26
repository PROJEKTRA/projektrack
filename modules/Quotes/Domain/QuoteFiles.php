<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Audit\AuditLog;
use App\Files\FileStore;
use App\Models\StoredFile;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * The files that go out with a quote (S-1835). The names, sizes and hashes are sealed with the
 * version; what is mailed or offered must still be the bytes that were sealed.
 *
 * @phpstan-type Sealed array{id: string, name: string, bytes: int, sha256: string}
 */
final readonly class QuoteFiles
{
    public const int LIMIT = 10;

    /** All files of a quote together; more go by the link. */
    public const int MAIL_BYTES = 10 * 1024 * 1024;

    public function __construct(private FileStore $store, private AuditLog $audit) {}

    /** @return Collection<int, QuoteFile> */
    public function of(QuoteVersion $version): Collection
    {
        return QuoteFile::query()->with('file')->where('quote_version_id', $version->id)->orderBy('position')->orderBy('id')->get()->toBase();
    }

    /**
     * As they are sealed with the version.
     *
     * @return list<Sealed>
     */
    public function content(QuoteVersion $version): array
    {
        return array_values($this->of($version)->map(fn (QuoteFile $f): array => ['id' => $f->file_id, 'name' => $f->file->original_name, 'bytes' => $f->file->size_bytes, 'sha256' => $f->file->sha256])->all());
    }

    public function add(Quote $quote, UploadedFile $upload, User $actor): QuoteFile
    {
        return DB::transaction(function () use ($quote, $upload, $actor): QuoteFile {
            $version = $this->draft($quote);
            $there = $this->of($version);
            if ($there->count() >= self::LIMIT) {
                throw ValidationException::withMessages(['file' => __('quotes:errors.files_limit', ['limit' => self::LIMIT])]);
            }
            $file = $this->store->store($upload, 'attachments', $actor);
            $added = QuoteFile::query()->create(['quote_version_id' => $version->id, 'file_id' => $file->id, 'position' => ($there->last()->position ?? 0) + 1]);
            $this->audit->record('quotes.file_added', $quote, ['number' => $quote->number, 'version' => $version->version, 'file' => $file->id], $actor);

            return $added;
        });
    }

    public function remove(Quote $quote, string $id, User $actor): void
    {
        DB::transaction(function () use ($quote, $id, $actor): void {
            $version = $this->draft($quote);
            $row = QuoteFile::query()->where('quote_version_id', $version->id)->findOrFail($id);
            $this->audit->record('quotes.file_removed', $quote, ['number' => $quote->number, 'version' => $version->version, 'file' => $row->file_id], $actor);
            $this->drop([$row], $actor);
        });
    }

    /** @param list<string> $ids every file of the draft, in the new order */
    public function order(Quote $quote, array $ids, User $actor): void
    {
        DB::transaction(function () use ($quote, $ids, $actor): void {
            $version = $this->draft($quote);
            $there = $this->of($version)->keyBy('id');
            if (count($ids) !== $there->count() || array_diff($ids, $there->keys()->all()) !== []) {
                throw ValidationException::withMessages(['files' => __('quotes:errors.changed')]);
            }
            foreach ($ids as $i => $id) {
                $there->get($id)?->update(['position' => $i + 1]);
            }
            $this->audit->record('quotes.files_ordered', $quote, ['number' => $quote->number, 'version' => $version->version], $actor);
        });
    }

    /** The next version starts with the files of the one before. */
    public function carry(QuoteVersion $from, QuoteVersion $to): void
    {
        foreach ($this->of($from) as $f) {
            // One the scan found infected since stays behind.
            if (! $f->file->isInfected()) {
                QuoteFile::query()->create(['quote_version_id' => $to->id, 'file_id' => $f->file_id, 'position' => $f->position]);
            }
        }
    }

    public function clear(QuoteVersion $draft, ?User $actor): void
    {
        $this->drop($this->of($draft)->all(), $actor);
    }

    /**
     * What a sent version still offers, by the number of the file on it: neither one the scan
     * found infected nor one whose bytes are not those that were sealed.
     *
     * @param  array<mixed>  $content
     * @return array<int, array{file: StoredFile, name: string, bytes: int}>
     */
    public function offered(array $content): array
    {
        $sealed = array_values(array_filter(is_array($content['files'] ?? null) ? $content['files'] : [], is_array(...)));
        $stored = StoredFile::query()->whereIn('id', array_column($sealed, 'id'))->get()->keyBy('id');
        $offered = [];
        foreach ($sealed as $i => $f) {
            $file = is_string($f['id'] ?? null) ? $stored->get($f['id']) : null;
            if ($file !== null && ! $file->isInfected() && is_string($f['sha256'] ?? null) && hash_equals($f['sha256'], $file->sha256)) {
                $offered[$i + 1] = ['file' => $file, 'name' => is_string($f['name'] ?? null) ? $f['name'] : $file->original_name, 'bytes' => $file->size_bytes];
            }
        }

        return $offered;
    }

    /** The bytes as they were sealed; null when they are gone or were changed. */
    public function bytes(StoredFile $file): ?string
    {
        $bytes = Storage::disk($file->disk)->get($file->storage_key);

        return $bytes !== null && hash_equals($file->sha256, hash('sha256', $bytes)) ? $bytes : null;
    }

    /** @param array<QuoteFile> $rows */
    private function drop(array $rows, ?User $actor): void
    {
        foreach ($rows as $row) {
            $row->delete();
            // An earlier version may still hold it.
            if (QuoteFile::query()->where('file_id', $row->file_id)->doesntExist()) {
                $this->store->delete($row->file, $actor);
            }
        }
    }

    private function draft(Quote $quote): QuoteVersion
    {
        $version = Quote::query()->whereKey($quote->id)->lockForUpdate()->firstOrFail()->latest();
        if (! $version->isDraft()) {
            throw ValidationException::withMessages(['file' => __('quotes:errors.files_sent')]);
        }

        return $version;
    }
}
