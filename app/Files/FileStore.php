<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Files;

use App\Audit\AuditLog;
use App\Models\StoredFile;
use App\Models\User;
use App\Tenancy\PlanLimit;
use App\Tenancy\TenantContext;
use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Safe uploads and downloads (S-0909, security baseline section 4):
 * - the type comes from the bytes (fileinfo), must be allowed in the
 *   context (config/uploads.php) and match the file name ending;
 * - size limit per context; empty files are refused;
 * - stored on the private disk under a random key without file name ending,
 *   so nothing uploaded is ever served by the web server or executed;
 * - images are re-encoded, which drops metadata and anything appended;
 * - when UPLOAD_CLAMD names a ClamAV daemon, the bytes are scanned and an infected file is refused;
 * - downloads only through signed links that expire and are bound to one user.
 */
final class FileStore
{
    public function __construct(
        private readonly TenantContext $tenants,
        private readonly AuditLog $audit,
        private readonly MalwareScan $scanner,
    ) {}

    /**
     * @param  array{mime: string, contents: string, scan: string}|null  $checked  what check() answered for this file, when it had to be read before it is kept
     *
     * @throws ValidationException
     */
    public function store(UploadedFile $upload, string $context, User $uploader, string $field = 'file', ?array $checked = null): StoredFile
    {
        ['mime' => $mime, 'contents' => $contents, 'scan' => $scan] = $checked ?? $this->check($upload, $context, $uploader, $field, true);

        $id = (string) Str::ulid();
        $key = 'tenants/'.$this->tenants->id().'/'.now()->format('Y/m').'/'.$id;
        $disk = config()->string('uploads.disk', 'local');

        Storage::disk($disk)->put($key, $contents, ['visibility' => 'private']);
        // A refused change leaves no file nobody knows of.
        DB::afterRollBack(fn () => Storage::disk($disk)->delete($key));

        $file = StoredFile::query()->create([
            'disk' => $disk,
            'storage_key' => $key,
            'original_name' => self::safeName($upload->getClientOriginalName()),
            'mime_type' => $mime,
            'size_bytes' => strlen($contents),
            'sha256' => hash('sha256', $contents),
            'scan_status' => $scan,
            'context' => $context,
            'uploaded_by' => $uploader->id,
        ]);

        // Type and size only; never the file name, which may be personal.
        $this->audit->record('files.uploaded', $file, ['context' => $context, 'mime' => $mime, 'bytes' => $file->size_bytes], $uploader);

        return $file;
    }

    /**
     * The same checks for a file that is only read and never kept (S-1864).
     *
     * @return array{mime: string, contents: string, scan: string}
     *
     * @throws ValidationException
     */
    public function check(UploadedFile $upload, string $context, User $uploader, string $field = 'file', bool $keep = false): array
    {
        $rules = config('uploads.contexts.'.$context);

        if (! is_array($rules)) {
            throw new InvalidArgumentException("Unknown upload context {$context}.");
        }

        $path = $upload->getRealPath();
        $size = $path !== false ? (int) filesize($path) : 0;
        $maxBytes = (is_int($rules['max_kb'] ?? null) ? $rules['max_kb'] : 0) * 1024;

        if ($path === false || ! $upload->isValid() || $size === 0) {
            throw ValidationException::withMessages([$field => __('core:files.error_empty')]);
        }

        if ($size > $maxBytes) {
            throw ValidationException::withMessages([$field => __('core:files.error_size', ['mb' => intdiv($maxBytes, 1024 * 1024)])]);
        }

        if ($keep) {
            $this->assertQuota($uploader, $size, $field);
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'application/octet-stream';
        /** @var array<string, list<string>> $types */
        $types = $rules['types'];

        if (! isset($types[$mime])) {
            throw ValidationException::withMessages([$field => __('core:files.error_type')]);
        }

        // The last ending counts: "invoice.pdf.php" is a php file. Of the name as it is kept, which is cut when it is too long.
        $extension = Str::lower(pathinfo(self::safeName($upload->getClientOriginalName()), PATHINFO_EXTENSION));

        if (! in_array($extension, $types[$mime], true)) {
            throw ValidationException::withMessages([$field => __('core:files.error_extension')]);
        }

        $contents = (string) file_get_contents($path);
        if (($rules['require_reencode'] ?? false) === true && ! function_exists('imagecreatefromstring')) {
            throw ValidationException::withMessages([$field => __('core:files.error_type')]);
        }

        $contents = $this->clean($mime, $contents, $field, $rules);
        try {
            $scan = $this->scanner->scan($contents, $field);
        } catch (ScanRefused $refused) {
            // Type only; never the file name.
            $refused->entry = ['context' => $context, 'mime' => $mime, 'reason' => $refused->reason];
            $this->noteRefusal($refused, $uploader);

            throw $refused;
        }

        return ['mime' => $mime, 'contents' => $contents, 'scan' => $scan];
    }

    /**
     * The entry of a refusal once more, for who kept the file inside a transaction: that took the entry back with all the rest.
     * Not by DB::afterRollBack: writing there would run what the transaction had put off until its commit.
     */
    public function noteRefusal(ScanRefused $refused, User $uploader): void
    {
        $this->audit->record('files.refused', null, $refused->entry ?? ['reason' => $refused->reason], $uploader);
    }

    /** A signed link for this user, valid for config uploads.link_minutes. */
    public function link(StoredFile $file, User $user, bool $inline = false): string
    {
        return URL::temporarySignedRoute(
            'files.download',
            now()->addMinutes(config()->integer('uploads.link_minutes', 5)),
            ['file' => $file->id, 'for' => $user->id, ...($inline && $file->isImage() ? ['inline' => 1] : [])],
        );
    }

    /** Who may read a file. 0.9: its uploader; attachments add their own rules. */
    public function canRead(StoredFile $file, User $user): bool
    {
        return ! $file->isInfected() && $file->uploaded_by !== null && $file->uploaded_by === $user->id;
    }

    public function download(StoredFile $file, bool $inline, ?string $name = null): StreamedResponse
    {
        // Whatever the caller checked before: a file the scan found infected leaves no way out.
        abort_if($file->isInfected(), 403);
        $inline = $inline && $file->isImage();
        $response = Storage::disk($file->disk)->response(
            $file->storage_key,
            $name ?? $file->original_name,
            [
                'Content-Type' => $file->mime_type,
                // A file can never run script or load anything, even if a browser misreads it.
                'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'none'; sandbox",
                'Cache-Control' => 'private, no-store',
            ],
            $inline ? 'inline' : 'attachment',
        );

        return $response;
    }

    /** Delete a file: content and record (audited without the name). */
    public function delete(StoredFile $file, ?User $actor): void
    {
        // Not before the change is final: one that is taken back keeps its file.
        DB::afterCommit(fn () => Storage::disk($file->disk)->delete($file->storage_key));
        $this->audit->record('files.deleted', $file, ['context' => $file->context], $actor);
        $file->delete();
    }

    /**
     * Re-encode images, so EXIF data and anything appended to them is gone.
     *
     * @param  array<array-key, mixed>  $rules  of the upload context; max_side may be stricter than the general one
     */
    private function clean(string $mime, string $contents, string $field, array $rules): string
    {
        if (! function_exists('imagecreatefromstring') || ! in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            return $contents;
        }

        // Read the declared size from the header before decoding: a few KB can
        // declare billions of pixels and exhaust memory (decompression bomb).
        $size = @getimagesizefromstring($contents);
        $width = is_array($size) ? (int) $size[0] : 0;
        $height = is_array($size) ? (int) $size[1] : 0;
        $maxSide = min(config()->integer('uploads.max_side', 10_000), is_int($rules['max_side'] ?? null) ? $rules['max_side'] : PHP_INT_MAX);

        if ($width < 1 || $height < 1 || $width > $maxSide || $height > $maxSide || $width * $height > config()->integer('uploads.max_pixels', 40_000_000)) {
            throw ValidationException::withMessages([$field => __('core:files.error_dimensions')]);
        }

        $image = @imagecreatefromstring($contents);

        if ($image === false) {
            throw ValidationException::withMessages([$field => __('core:files.error_type')]);
        }

        if ($mime !== 'image/jpeg') {
            imagesavealpha($image, true);
        } elseif (($turn = self::turned($contents)) !== 0 && $width * $height <= 20_000_000) {
            // shortcut: a larger photo stays as it lies, turning it takes as much memory again.
            $image = imagerotate($image, $turn, 0) ?: $image;
        }

        ob_start();
        match ($mime) {
            'image/png' => imagepng($image),
            'image/jpeg' => imagejpeg($image, null, 90),
            default => imagewebp($image, null, 90),
        };
        imagedestroy($image);

        return (string) ob_get_clean();
    }

    /** How far a photo has to be turned: phones save it lying and only note which way is up (S-1866). */
    private static function turned(string $jpeg): int
    {
        $at = strpos(substr($jpeg, 0, 65_536), "Exif\0\0");
        if ($at === false) {
            return 0;
        }
        $tiff = substr($jpeg, $at + 6, 65_536);
        [$short, $long] = str_starts_with($tiff, 'II') ? ['v', 'V'] : ['n', 'N'];
        $read = fn (string $format, int $from, int $bytes): int => is_array($found = @unpack($format, substr($tiff, $from, $bytes))) && is_int($found[1] ?? null) ? $found[1] : 0;
        $list = $read($long, 4, 4);
        for ($i = 0; $i < min($read($short, $list, 2), 100); $i++) {
            $entry = $list + 2 + $i * 12;
            if ($read($short, $entry, 2) === 0x0112) {
                return [3 => 180, 6 => -90, 8 => 90][$read($short, $entry + 8, 2)] ?? 0;
            }
        }

        return 0;
    }

    /**
     * @throws ValidationException
     */
    private function assertQuota(User $uploader, int $size, string $field): void
    {
        if (! $this->hasRoom($uploader, $size)) {
            throw ValidationException::withMessages([$field => __('core:files.error_quota')]);
        }
    }

    /** Whether so many bytes fit into the storage of the company and the daily share of the user. */
    public function hasRoom(User $uploader, int $size): bool
    {
        $mb = 1024 * 1024;
        $tenantBytes = (int) StoredFile::query()->sum('size_bytes');
        $todayBytes = (int) StoredFile::query()
            ->where('uploaded_by', $uploader->id)
            ->where('created_at', '>=', now()->subDay())
            ->sum('size_bytes');

        return $tenantBytes + $size <= $this->quotaMb() * $mb
            && $todayBytes + $size <= config()->integer('uploads.quota_user_daily_mb', 500) * $mb;
    }

    /** Storage of the company. A workspace nobody pays for gets less, so that many of them do not fill the disk (SGN-3). */
    public function quotaMb(): int
    {
        $quota = config()->integer('uploads.quota_tenant_mb', 10_240);

        return app(PlanLimit::class)->free() ? min($quota, config()->integer('uploads.quota_free_mb', 1_024)) : $quota;
    }

    /** The name shown and offered for download, without paths or control characters. */
    public static function safeName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        // Control and format characters (U+202E would show photo<RLO>gpj.pdf as photofdp.jpg).
        $name = (string) preg_replace('/[\x00-\x1F\x7F\p{Cf}]+/u', '', $name);

        return Str::limit($name !== '' ? $name : 'file', 200, '');
    }
}
