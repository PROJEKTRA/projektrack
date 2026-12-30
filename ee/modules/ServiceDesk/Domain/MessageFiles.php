<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Authorization\UserType;
use App\Files\FileStore;
use App\Files\ScanRefused;
use App\I18n\Formats;
use App\Models\StoredFile;
use App\Models\User;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Files of messages between customer and company (S-1973). Files of the task are never among them. */
final readonly class MessageFiles
{
    public const int PER_MESSAGE = 10;

    /** What one account of the portal may send in 24 hours. */
    public const int DAILY_MB = 100;

    public function __construct(private FileStore $store, private Limits $limits) {}

    /**
     * @param  list<UploadedFile>  $files
     *
     * @throws ValidationException which leaves the message unsent, so that its writer keeps the text
     */
    public function keep(ServiceMessage $message, array $files, User $author): void
    {
        if ($files === []) {
            return;
        }
        $refuse = fn (string $why): never => throw ValidationException::withMessages(['files' => $why]);
        count($files) <= self::PER_MESSAGE || $refuse(__('servicedesk:portal.files_count', ['count' => self::PER_MESSAGE]));
        if ($author->user_type === UserType::Portal) {
            // Two uploads at once wait for each other.
            User::query()->whereKey($author->id)->lockForUpdate()->first();
            $today = StoredFile::query()->where('uploaded_by', $author->id)->where('created_at', '>', now()->subDay());
            $used = (int) (clone $today)->sum('size_bytes') + array_sum(array_map(fn (UploadedFile $f): int => (int) $f->getSize(), $files));
            if ($used > self::DAILY_MB * 1024 * 1024) {
                $first = $today->orderBy('created_at')->first()?->created_at;
                $refuse(__('servicedesk:portal.files_today', ['mb' => self::DAILY_MB, 'time' => ($first ?? now())->copy()->addDay()->setTimezone(app(Formats::class)->for($author)->timezone)->format('H:i')]));
            }
        }
        if ($author->user_type === UserType::Portal && ! $this->limits->hasRoom(array_sum(array_map(fn (UploadedFile $f): int => (int) $f->getSize(), $files)))) {
            $refuse(__('servicedesk:portal.files_full'));
        }
        foreach ($files as $file) {
            try {
                $stored = $this->store->store($file, 'attachments', $author, 'files');
            } catch (ValidationException $e) {
                // Says which one, of the ten.
                $text = FileStore::safeName($file->getClientOriginalName()).': '.$e->validator->errors()->first();
                throw $e instanceof ScanRefused ? $e->saying('files', $text) : ValidationException::withMessages(['files' => $text]);
            }
            ServiceMessageFile::query()->create(['service_message_id' => $message->id, 'file_id' => $stored->id]);
        }
    }

    /**
     * Saves a message with its files, all or nothing. That a file was refused as malware stays in the audit log all the
     * same: staff have to learn that an account sends it.
     *
     * @template T
     *
     * @param  Closure(): T  $save
     * @return T
     */
    public function saving(User $author, Closure $save): mixed
    {
        try {
            return DB::transaction(function () use ($author, $save): mixed {
                // The access of a customer can end, and all their words be erased, while a message is on its way: it waits
                // for that, and is not kept afterwards.
                // For a mail the technical account is held instead: an erasure waits until the mail stands, and finds it.
                $locked = in_array($author->user_type, [UserType::Portal, UserType::Service], true) ? User::query()->whereKey($author->id)->lockForUpdate()->firstOrFail() : null;
                abort_if($author->user_type === UserType::Portal && $locked->deactivated_at !== null, 404);

                return $save();
            }, 3);
        } catch (ScanRefused $refused) {
            $this->store->noteRefusal($refused, $author);

            throw $refused;
        } catch (LimitReached $reached) {
            $this->limits->reached($author);

            throw $reached;
        }
    }

    public function remove(ServiceMessage $message, ?User $actor): void
    {
        foreach ($message->files()->get() as $file) {
            $this->store->delete($file, $actor);
        }
    }

    /** @return array{id: string, name: string, bytes: int, scanned: bool} */
    public static function row(StoredFile $file): array
    {
        return ['id' => $file->id, 'name' => $file->original_name, 'bytes' => $file->size_bytes, 'scanned' => $file->scan_status !== 'skipped'];
    }
}
