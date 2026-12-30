<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Domain;

use App\Audit\AuditLog;
use App\Files\FileStore;
use App\Files\MalwareScan;
use App\Files\ScanRefused;
use App\Models\StoredFile;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Modules\EinvoiceInbound\Contracts\ImapServer;
use Modules\EinvoiceInbound\Contracts\MailboxUnreachable;
use Modules\EinvoiceInbound\Contracts\MailMessage;
use Modules\EinvoiceInbound\Contracts\ReadsMailbox;
use Throwable;

/**
 * E-invoices that arrive by mail (PRD-INV-14). A mail is read once and stays in
 * the mailbox as it is. Whatever it claims, its invoices wait for a person
 * like uploaded ones.
 */
final class Mailboxes implements ReadsMailbox
{
    /** Mails per check; the rest follow at the next one. */
    private const int PER_RUN = 20;

    private const int MAX_MAIL = 15 * 1024 * 1024;

    /** Of a mailbox in 24 hours, so strangers cannot fill the storage unseen. */
    private const int DAY_FILES = 200;

    private const int DAY_BYTES = 200 * 1024 * 1024;

    private const int KEEP_DAYS = 90;

    /**
     * The probe of the virus scanner, asked once per check (null: not asked yet; its answer null means it works).
     *
     * @var array{0: string|null}|null
     */
    private ?array $probed = null;

    public function __construct(
        private readonly ImapServer $server,
        private readonly IncomingInvoices $invoices,
        private readonly AuditLog $audit,
        private readonly FileStore $files,
    ) {}

    public function current(): ?Mailbox
    {
        return Mailbox::query()->first();
    }

    public function reads(string $host, string $username): bool
    {
        $mailbox = $this->current();

        return $mailbox !== null && ImapServer::same($mailbox->host, $mailbox->username, $host, $username);
    }

    /** Signs in before anything is saved. Only mails that arrive from now on are read. */
    public function save(string $host, string $username, #[\SensitiveParameter] string $password, User $actor): void
    {
        $mailbox = $this->current();
        if ($password === '') {
            // The stored password goes to no other server or account than the one it was entered for.
            if ($mailbox === null || $mailbox->host !== $host || $mailbox->username !== $username) {
                throw ValidationException::withMessages(['password' => __('einvoice_inbound:errors.mail_password')]);
            }
            $password = $mailbox->password;
        }
        if (ImapServer::taken($host, $username, self::class)) {
            throw ValidationException::withMessages(['username' => __('einvoice_inbound:errors.mail_taken')]);
        }
        try {
            $imap = $this->server->open($host);
            $imap->login($username, $password);
            $inbox = $imap->inbox();
            $imap->close();
        } catch (MailboxUnreachable $e) {
            throw ValidationException::withMessages(['host' => __("einvoice_inbound:errors.{$e->getMessage()}")]);
        }

        DB::transaction(function () use ($mailbox, $host, $username, $password, $inbox, $actor): void {
            $same = $mailbox !== null && $mailbox->host === $host && $mailbox->username === $username && $mailbox->uid_validity === $inbox['validity'];
            $values = [
                'host' => $host, 'username' => $username, 'password' => $password, 'uid_validity' => $inbox['validity'],
                'last_uid' => $same ? $mailbox->last_uid : $inbox['next'] - 1, 'checked_at' => now(), 'error' => null, 'set_up_by' => $actor->id,
            ];
            if ($mailbox === null) {
                $mailbox = Mailbox::query()->create($values);
            } else {
                $mailbox->update($values);
            }
            $this->audit->record('einvoice_inbound.mailbox_saved', $mailbox, ['host' => $host], $actor);
        });
    }

    public function remove(User $actor): void
    {
        $mailbox = $this->current();
        if ($mailbox !== null) {
            DB::transaction(function () use ($mailbox, $actor): void {
                $this->audit->record('einvoice_inbound.mailbox_removed', $mailbox, ['host' => $mailbox->host], $actor);
                IncomingMail::query()->where('mailbox_id', $mailbox->id)->delete();
                $mailbox->delete();
            });
        }
    }

    /** @return int invoices taken in */
    public function check(): int
    {
        IncomingMail::query()->where('created_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
        $mailbox = $this->current();
        $actor = $mailbox === null ? null : User::query()->find($mailbox->set_up_by);
        if ($mailbox === null || $actor === null) {
            return 0;
        }
        $count = 0;
        $error = null;
        $this->probed = null;
        // What is left waits for the next check; between mails only, so a mail is never left half read, and the first one is always taken.
        $deadline = microtime(true) + config()->integer('uploads.scan_budget', 120);
        $started = false;
        try {
            $imap = $this->server->open($mailbox->host);
            $imap->login($mailbox->username, $mailbox->password);
            $inbox = $imap->inbox();
            if ($inbox['validity'] === $mailbox->uid_validity) {
                $uids = $imap->after($mailbox->last_uid);
            } else {
                // The server numbered its mails anew: look through those since the last check; files already taken in are refused.
                $uids = $imap->since((int) ($mailbox->checked_at ?? now())->timestamp);
                $mailbox->update(['uid_validity' => $inbox['validity'], 'last_uid' => ($uids[0] ?? $inbox['next']) - 1]);
            }
            foreach (array_slice($uids, 0, self::PER_RUN) as $uid) {
                if ($started && microtime(true) >= $deadline) {
                    break;
                }
                $started = true;
                $raw = $imap->mail($uid, self::MAX_MAIL);
                if ($raw !== null && ! $this->hasRoom(strlen($raw), $actor)) {
                    // It waits in the mailbox until there is room again.
                    $error = 'mail_quota';
                    break;
                }
                // First the mark, then the work: a mail that breaks something is not tried again and again, but shown.
                $before = $mailbox->last_uid;
                $mailbox->update(['last_uid' => $uid]);
                $taken = $this->take($mailbox, $uid, $raw, $actor);
                if ($taken === null) {
                    // The virus scanner gave no answer: the mark goes back and this mail is tried again at the next check.
                    $mailbox->update(['last_uid' => $before]);
                    $error = 'mail_scan';
                    break;
                }
                $count += $taken;
            }
            $imap->close();
            $mailbox->update(['checked_at' => now(), 'error' => $error]);
        } catch (MailboxUnreachable $e) {
            $mailbox->update(['error' => $e->getMessage()]);
        } catch (Throwable $e) {
            report($e);
            $mailbox->update(['error' => 'mail_failed']);
        }

        return $count;
    }

    private function hasRoom(int $bytes, User $actor): bool
    {
        $today = StoredFile::query()->whereIn('id', IncomingInvoice::query()->whereNotNull('sender')->where('created_at', '>=', now()->subDay())->select('file_id'));

        return $today->count() < self::DAY_FILES && (int) $today->sum('size_bytes') + $bytes <= self::DAY_BYTES && $this->files->hasRoom($actor, $bytes);
    }

    /** @return int|null invoices taken in; null when the virus scanner gave no answer, so that nothing of the mail is kept */
    private function take(Mailbox $mailbox, int $uid, ?string $raw, User $actor): ?int
    {
        $mail = IncomingMail::query()->create(['mailbox_id' => $mailbox->id, 'uid' => $uid, 'sender' => '', 'subject' => '', 'results' => null]);
        if ($raw === null) {
            return 0;
        }
        $count = 0;
        $retry = false;
        try {
            $message = MailMessage::read($raw);
            $mail->update(['sender' => $message->sender, 'subject' => $message->subject]);
            $results = [];
            $folder = storage_path('framework/sheets');
            File::ensureDirectoryExists($folder, 0700);
            foreach ($message->files as $file) {
                // A file can end this process: what is left of it here is cleared every hour.
                $path = (string) tempnam($folder, 'ein');
                try {
                    File::put($path, $file['content']);
                    $invoice = $this->invoices->receive(new UploadedFile($path, $file['name'], null, null, true), $actor, $message->sender);
                    $results[] = ['file' => $file['name'], 'invoice' => $invoice->id, 'error' => null];
                    $count++;
                } catch (ValidationException $e) {
                    // A file without an answer while the scanner passes its own probe is the problem: it is refused, so it cannot hold up every later mail.
                    if ($e instanceof ScanRefused && in_array($e->reason, ['unavailable', 'unreachable'], true) && ($this->probed ??= [app(MalwareScan::class)->probe()])[0] !== null) {
                        $retry = true;

                        break;
                    }
                    $results[] = ['file' => $file['name'], 'invoice' => null, 'error' => $e->getMessage()];
                } catch (Throwable $e) {
                    // The other files of the mail are read all the same.
                    report($e);
                    $results[] = ['file' => $file['name'], 'invoice' => null, 'error' => (string) __('einvoice_inbound:errors.mail_failed')];
                } finally {
                    File::delete($path);
                }
            }
            if ($retry) {
                $mail->delete();

                return null;
            }
            $mail->update(['results' => $results]);
        } catch (Throwable $e) {
            // Shown as a mail that could not be read; the next one goes on.
            report($e);
        }

        return $count;
    }
}
