<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Audit\AuditLog;
use App\Files\FileStore;
use App\Files\MalwareScan;
use App\Files\ScanRefused;
use App\Models\User;
use App\Privacy\OneAddress;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Crm\Contracts\ContactDirectory;
use Modules\EinvoiceInbound\Contracts\WholeMail;
use RuntimeException;
use Throwable;

/**
 * What becomes of a mail (S-1901, S-1977, S-1999): a request, a message in one, or it waits for a person. Whatever a
 * mail says of its sender is a claim, so it opens nothing: it adds words to what the customer reads already, and
 * whatever does not fit together waits. First it is kept, then it is decided, so that nothing is lost on the way.
 *
 * @phpstan-type Way array{status: string, reason: string|null, company_id: string, contact_id: string|null, name: string, request_id: string|null}
 */
final class IncomingMails
{
    /** A mail that waits, or is spam, is kept so many days, and that it was there so many. */
    public const int KEEP_DAYS = 30;

    private const int LOG_DAYS = 90;

    /** Files and text of mails that wait, of all senders together in 24 hours. */
    private const int STRANGERS_MB = 200;

    /** Points of a picture, and of all pictures of a mail: each is drawn anew, which takes 4 to 8 bytes and time for each point. */
    private const int PHOTO = 25_000_000;

    private const int PICTURE = 20_000_000;

    private const int PICTURES = 75_000_000;

    /** Whether the virus scanner answers at all, asked once for each check. */
    private ?bool $scans = null;

    public function __construct(private readonly Requests $requests, private readonly Senders $senders, private readonly Robot $robot, private readonly MessageFiles $files, private readonly FileStore $store, private readonly ContactDirectory $contacts, private readonly CompanyDirectory $companies, private readonly MailCare $care, private readonly AuditLog $audit, private readonly Limits $limits, private readonly RequestMailboxes $mailboxes) {}

    /**
     * Takes one mail in.
     *
     * @param  string|null  $raw  null when it is too large to be read
     * @param  string  $head  its first lines, of such a mail
     * @return bool false when the virus scanner gave no answer: nothing was kept and the mail is read again
     */
    public function take(ServiceMailbox $mailbox, int $uid, ?string $raw, string $head, CarbonInterface $arrivedAt): bool
    {
        // First the row, then the work: a mail that ends this process is not tried again and again, but shown.
        $row = InboundMail::query()->create(['mailbox_id' => $mailbox->id, 'uid' => $uid, 'status' => 'unreadable', 'arrived_at' => $arrivedAt->isFuture() ? now() : $arrivedAt]);
        try {
            $mail = WholeMail::read($raw ?? "{$head}\r\n\r\n");
            $key = WholeMail::fingerprint($raw ?? $head);
            if (($raw !== null && $this->mailboxes->isTest($mailbox, $mail)) || InboundMail::query()->where('mail_key', $key)->exists()) {
                $row->delete();

                return true;
            }
            $way = $raw === null ? self::waits('too_large') : $this->way($mailbox, $mail);
            if ($mail->kind === 'returned') {
                $way['request_id'] = $this->care->returned($mail);
            }
            $way = $this->keep($mailbox, $row, $mail, $key, $way);
            if ($way === null) {
                $row->delete();

                return false;
            }
        } catch (Throwable $e) {
            self::tell($e);

            return true;
        }
        try {
            if ($way['status'] === 'request') {
                $this->request($row, $way['company_id'], $way['contact_id'], $way['name'], null, $mail->kind === 'person');
            } elseif ($way['status'] === 'message') {
                $this->message($row, ServiceRequest::query()->findOrFail($way['request_id']), $way['name'], null);
            } elseif ($way['status'] === 'machine' && $way['request_id'] !== null) {
                $this->care->counted(ServiceRequest::query()->findOrFail($way['request_id']));
            } elseif ($way['reason'] === 'staff') {
                $this->tellStaff((string) $mail->from);
            }
        } catch (Throwable $e) {
            // It waits for a person now, with everything in it.
            self::tell($e);
        }

        return true;
    }

    /**
     * Makes a request of a mail that waits, for a customer somebody chose.
     *
     * @throws ValidationException
     */
    public function toRequest(InboundMail $mail, string $companyId, ?string $contactId, bool $addContact, User $by): ServiceRequest
    {
        $this->companies->isActive($companyId) || throw ValidationException::withMessages(['company_id' => __('servicedesk:mail.error.company')]);
        $contact = $contactId === null ? null : $this->contacts->find($contactId);
        if ($contactId !== null && ($contact === null || $contact['company_id'] !== $companyId)) {
            throw ValidationException::withMessages(['contact_id' => __('servicedesk:errors.contact')]);
        }
        $email = (string) $mail->email;
        self::open($mail);

        return DB::transaction(function () use ($mail, $companyId, $contact, $addContact, $email, $by): ServiceRequest {
            if ($contact === null && $addContact && $email !== '') {
                $this->companies->rememberContact($companyId, $email, $by, (string) $mail->sender);
            }
            // Whoever has this address at this customer is meant, also when nobody said so.
            $own = $email === '' ? null : array_find($this->contacts->withAddress($email), fn (array $c): bool => $c['company_id'] === $companyId);
            $contact ??= $own;

            // A contact who was only chosen did not write it.
            return $this->request($mail, $companyId, $contact['id'] ?? null, $contact !== null && $contact['id'] === ($own['id'] ?? null) ? $contact['name'] : '', $by, true);
        });
    }

    /** @throws ValidationException */
    public function toMessage(InboundMail $mail, ServiceRequest $request, User $by): void
    {
        self::open($mail);
        $this->message($mail, $request, '', $by);
    }

    public function spam(InboundMail $mail, User $by): void
    {
        if (in_array($mail->status, ['waiting', 'unreadable'], true)) {
            $mail->update(['status' => 'spam', 'decided_by' => $by->id]);
            $this->audit->record('servicedesk.mail_spam', $mail, [], $by);
        }
    }

    /**
     * Removes all that waits of one sender, up to the last one that was seen (S-1992).
     *
     * @return int how many
     */
    public function emptyGroup(string $email, string $last, User $by): int
    {
        $mails = OneAddress::rows(InboundMail::query()->where('status', 'waiting')->where('id', '<=', $last), 'email', mb_strtolower($email));
        $mails->each($this->empty(...));
        // The audit log keeps no address.
        $mails->isEmpty() || $this->audit->record('servicedesk.mails_removed', null, ['count' => $mails->count()], $by);

        return $mails->count();
    }

    /** The sender, or everybody unknown with the same domain, goes to spam from now on; what waits of them goes there too. */
    public function block(InboundMail $mail, bool $domain, User $by): void
    {
        $email = $mail->email ?? throw ValidationException::withMessages(['mail' => __('servicedesk:mail.error.no_sender')]);
        DB::transaction(function () use ($email, $domain, $by): void {
            $blocked = $domain ? BlockedSender::query()->firstOrCreate(['domain' => BlockedSender::domainOf($email)], ['blocked_by' => $by->id])
                : OneAddress::rows(BlockedSender::query(), 'email', $email)->first() ?? BlockedSender::query()->create(['email' => $email, 'blocked_by' => $by->id]);
            foreach (InboundMail::query()->where('status', 'waiting')->whereNotNull('email')->select(['id', 'email'])->get()->groupBy('email') as $address => $mails) {
                $address = (string) $address;
                if ($address === $email || ($domain && BlockedSender::blocks($address, $this->senders->isKnown($address)))) {
                    InboundMail::query()->whereKey($mails->modelKeys())->update(['status' => 'spam', 'reason' => 'blocked', 'decided_by' => $by->id]);
                }
            }
            // The audit log keeps no address: who was erased must not stand there.
            $this->audit->record('servicedesk.sender_blocked', $blocked, ['domain' => $domain], $by);
        });
    }

    public function unblock(BlockedSender $sender, User $by): void
    {
        $this->audit->record('servicedesk.sender_unblocked', $sender, ['domain' => $sender->domain !== null], $by);
        $sender->delete();
    }

    /** What nobody decided on goes after its time, the row of it later. */
    public function clean(): void
    {
        try {
            InboundMail::query()->whereIn('status', ['waiting', 'spam', 'unreadable'])->where('created_at', '<', now()->subDays(self::KEEP_DAYS))->eachById($this->empty(...), 100);
            InboundMail::query()->whereNotIn('status', ['waiting', 'spam', 'unreadable'])->where('created_at', '<', now()->subDays(self::LOG_DAYS))->delete();
        } catch (Throwable $e) {
            // It stops neither the mails of this company nor those of the others.
            self::tell($e);
        }
    }

    /** Words, sender and files go; that a mail was there stays, so that it is not read again. */
    public function empty(InboundMail $mail): void
    {
        DB::transaction(function () use ($mail): void {
            foreach ($mail->files()->get() as $file) {
                $this->store->delete($file, null);
            }
            $mail->update(['status' => in_array($mail->status, ['waiting', 'spam', 'unreadable'], true) ? 'gone' : $mail->status, 'email' => null, 'sender' => null, 'subject' => null, 'body' => null, 'text_bytes' => 0, 'held_back' => null, 'mail_id' => null]);
        });
    }

    /**
     * Where a mail goes by itself. In this order, and each step only makes it wait.
     *
     * @return Way
     */
    private function way(ServiceMailbox $mailbox, WholeMail $mail): array
    {
        if ($mail->kind === 'returned') {
            return self::ends('returned');
        }
        $from = $mail->from;
        if ($from === null) {
            return $mail->kind === 'reply' ? self::ends('machine') : self::waits('no_sender');
        }
        $known = $this->senders->isKnown($from);
        if (BlockedSender::blocks($from, $known)) {
            return self::ends('spam', 'blocked');
        }
        [$named, $sent] = MailThread::find($mail->answersTo);
        $request = $sent === null ? null : ServiceRequest::query()->find($sent->service_request_id);
        if ($mail->kind === 'reply') {
            return self::ends('machine', null, $request?->id);
        }
        if (ServiceMailbox::query()->get()->contains(fn (ServiceMailbox $m): bool => in_array($from, [mb_strtolower($m->address), mb_strtolower($m->username)], true))) {
            return self::waits('own_address');
        }
        if ($mail->checkFailed) {
            return self::waits('check', $request?->id);
        }
        if ($this->senders->staff($from) !== null) {
            return self::waits('staff');
        }
        if ($named) {
            // The key finds the request. Only who gets its mails may write there: a key can be passed on.
            return match (true) {
                $request === null => self::waits('unknown_key'),
                // A rule closed it, and the days to open it again are over: a new one that names the old one (S-2003).
                $request->rule_closed_at !== null && ! $this->requests->canOpen($request) && $this->senders->isReader($request, $from) => ($why = $this->limits->mail($from, 'request')) !== null ? self::waits($why, $request->id)
                    : ['status' => 'request', 'reason' => null, 'company_id' => $request->company_id, 'contact_id' => $request->contact_id, 'name' => $this->contacts->find((string) $request->contact_id)['name'] ?? '', 'request_id' => $request->id],
                $this->senders->isReader($request, $from) => ($why = $this->limits->mail($from, 'message')) !== null ? self::waits($why, $request->id) : ['status' => 'message', 'reason' => null, 'company_id' => $request->company_id, 'contact_id' => $request->contact_id, 'name' => $this->contacts->find((string) $request->contact_id)['name'] ?? '', 'request_id' => $request->id],
                default => self::waits('other_address', $request->id),
            };
        }
        if (! $known) {
            return self::waits('unknown');
        }
        $contacts = $this->senders->contacts($from);
        if (count($contacts) !== 1) {
            return self::waits($contacts === [] ? 'no_access' : 'several');
        }
        if ($mail->kind === 'list') {
            return self::waits('list');
        }
        $why = $this->limits->mail($from, 'request');
        if ($why !== null) {
            return self::waits($why);
        }

        return ['status' => 'request', 'reason' => null, 'request_id' => null, ...$contacts[0]];
    }

    /** @return Way */
    private static function waits(string $why, ?string $requestId = null): array
    {
        return self::ends('waiting', $why, $requestId);
    }

    /** @return Way */
    private static function ends(string $status, ?string $why = null, ?string $requestId = null): array
    {
        return ['status' => $status, 'reason' => $why, 'company_id' => '', 'contact_id' => null, 'name' => '', 'request_id' => $requestId];
    }

    /**
     * Keeps words and files. A mail that goes on by itself waits as well until it has arrived there.
     *
     * @param  Way  $way
     * @return Way|null where it goes now, or null when the virus scanner does not answer
     */
    private function keep(ServiceMailbox $mailbox, InboundMail $row, WholeMail $mail, string $key, array $way): ?array
    {
        $values = ['mail_key' => $key, 'kind' => $mail->kind, 'email' => $mail->from, 'sender' => mb_substr($mail->name, 0, 191), 'subject' => $mail->subject, 'sender_check' => mb_substr($mail->check, 0, 100) ?: null, 'mail_id' => $mail->id];
        if (in_array($way['status'], ['machine', 'returned'], true)) {
            $row->update([...$values, 'status' => $way['status'], 'reason' => $way['reason'], 'service_request_id' => $way['request_id']]);

            return $way;
        }
        $robot = $this->robot->account();

        try {
            return $this->files->saving($robot, function () use ($mailbox, $row, $mail, $values, $robot, $way): array {
                $content = $this->content($row, $mail, $robot, self::goes($way));
                // Looking into the files takes time. Whoever was erased until now is no contact any more; whoever is erased
                // from now on finds this mail, because both hold the technical account.
                $way = self::goes($way) ? $this->way($mailbox, $mail) : $way;
                $row->update([...$values, ...$content, 'status' => self::goes($way) ? 'waiting' : $way['status'], 'reason' => self::goes($way) ? 'interrupted' : $way['reason'], 'service_request_id' => $way['request_id']]);

                return $way;
            });
        } catch (ScanRefused) {
            return null;
        }
    }

    /** @param Way $way */
    private static function goes(array $way): bool
    {
        return in_array($way['status'], ['request', 'message'], true);
    }

    /**
     * @return array{body: string, text_bytes: int, bytes: int, held_back: list<array{name: string, why: string}>|null}
     *
     * @throws ScanRefused when the virus scanner does not answer: then nothing of the mail is kept
     */
    private function content(InboundMail $row, WholeMail $mail, User $robot, bool $goes): array
    {
        $room = $this->room($mail->from, $goes);
        // Strangers who sent too much today are still heard, but not at length.
        $text = $goes || strlen($mail->text) <= $room ? $mail->text : mb_substr($mail->text, 0, MailWords::LENGTH);
        $room -= $goes ? 0 : strlen($text);
        $held = array_map(fn (string $name): array => ['name' => FileStore::safeName($name), 'why' => 'count'], $mail->more);
        $bytes = 0;
        $points = 0;
        foreach ($mail->files as $file) {
            $size = strlen($file['content']);
            $picture = @getimagesizefromstring($file['content']);
            $drawn = $picture === false ? 0 : $picture[0] * $picture[1];
            $why = match (true) {
                $bytes + $size > $room => 'today',
                $picture !== false && ($drawn > ($picture[2] === IMAGETYPE_JPEG ? self::PHOTO : self::PICTURE) || $points + $drawn > self::PICTURES) => 'pixels',
                default => $this->file($row, $file, $robot),
            };
            $points += $why === 'pixels' ? 0 : $drawn;
            if ($why === null) {
                $bytes += $size;
            } else {
                $held[] = ['name' => FileStore::safeName($file['name']), 'why' => $why];
            }
        }
        if ($mail->cut || $text !== $mail->text) {
            $held[] = ['name' => '', 'why' => 'cut'];
        }

        return ['body' => $text, 'text_bytes' => strlen($text), 'bytes' => $bytes, 'held_back' => $held === [] ? null : $held];
    }

    /** Bytes this mail may still bring: of its sender like an account of the portal, and of all who wait together. */
    private function room(?string $from, bool $goes): int
    {
        $today = fn () => InboundMail::query()->where('created_at', '>', now()->subDay());
        $own = MessageFiles::DAILY_MB * 1024 * 1024 - (int) $today()->where('email', $from)->sum('bytes');

        $strangers = $today()->whereIn('status', ['waiting', 'spam', 'gone']);

        return $goes ? $own : min($own, self::STRANGERS_MB * 1024 * 1024 - (int) (clone $strangers)->sum('bytes') - (int) $strangers->sum('text_bytes'));
    }

    /**
     * @param  array{name: string, content: string}  $file
     * @return string|null why the file does not come through: a key of servicedesk:portal.held
     *
     * @throws ScanRefused when the scanner does not answer at all
     */
    private function file(InboundMail $row, array $file, User $robot): ?string
    {
        $folder = storage_path('framework/sheets');
        File::ensureDirectoryExists($folder, 0700);
        // A file can end this process: what is left of it here is cleared every hour.
        $path = (string) tempnam($folder, 'srv');
        try {
            File::put($path, $file['content']);
            $stored = $this->store->store(new UploadedFile($path, $file['name'], null, null, true), 'attachments', $robot, 'files');
            InboundFile::query()->create(['service_inbound_mail_id' => $row->id, 'file_id' => $stored->id]);

            return null;
        } catch (ScanRefused $e) {
            if (in_array($e->reason, ['unavailable', 'unreachable'], true) && ($this->scans ??= app(MalwareScan::class)->probe() === null) === false) {
                throw $e;
            }

            // A file without an answer while the scanner answers otherwise is the problem itself.
            return $e->reason === 'infected' ? 'virus' : 'scan';
        } catch (ValidationException) {
            return 'type';
        } finally {
            File::delete($path);
        }
    }

    private function message(InboundMail $mail, ServiceRequest $request, string $name, ?User $by): void
    {
        [$body, $quoted] = MailWords::split((string) $mail->body, true);
        // The account of the contact wrote it only when the mail came from its address.
        $account = $by === null ? $this->senders->account($request->company_id, $request->contact_id) : null;
        $this->requests->answer($request, $account, $body === '' ? null : $body, [], null, new MailOrigin($mail, $this->robot->account(), $name !== '' ? $name : ($mail->sender ?: (string) $mail->email), $mail->email, $body, $quoted, $by, false));
        $this->care->counted($request);
    }

    /** Somebody of the company wrote to the mailbox: they learn, once in an hour, that no customer reads it. */
    private function tellStaff(string $email): void
    {
        if (InboundMail::query()->where('email', $email)->where('reason', 'staff')->where('created_at', '>', now()->subHour())->count() === 1) {
            $this->senders->staff($email)?->notify(new ByMailNotice(null));
        }
    }

    private function request(InboundMail $mail, string $companyId, ?string $contactId, string $name, ?User $by, bool $receipt): ServiceRequest
    {
        $email = (string) $mail->email;
        $mailbox = ServiceMailbox::query()->find($mail->mailbox_id);
        $type = $mailbox?->request_type_id === null ? null : RequestType::query()->find($mailbox->request_type_id);
        [$body, $quoted] = MailWords::split((string) $mail->body, false);
        // The receipt goes only to who wrote, and the account wrote it only then: never somebody who was chosen for the mail.
        $wrote = $email !== '' && $this->senders->reaches($companyId, $contactId, $email);
        $origin = new MailOrigin($mail, $this->robot->account(), $name !== '' ? $name : ($mail->sender ?: $email), $email === '' ? null : $email, $body, $quoted, $by, $receipt && $wrote && self::receipts($email) < 5);

        // A mail with the key of a request that somebody made a new one of: staff read which one it was.
        $follows = $mail->service_request_id === null ? null : ServiceRequest::query()->where('company_id', $companyId)->whereKey($mail->service_request_id)->first()?->id;

        return $this->requests->arrive(['company_id' => $companyId, 'contact_id' => $contactId, 'type' => $type, 'subject' => $origin->subject(), 'body' => $body === '' ? null : $body, 'answers' => [], 'files' => [], 'sent_key' => null, 'follows_id' => $follows], $wrote ? $this->senders->account($companyId, $contactId) : null, $origin);
    }

    /** Two machines that write to each other end here. */
    private static function receipts(string $email): int
    {
        return ServiceMail::query()->where('recipient', $email)->where('kind', 'receipt')->where('created_at', '>', now()->subHour())->count();
    }

    /** @throws ValidationException */
    private static function open(InboundMail $mail): void
    {
        $mail->undecided() || throw ValidationException::withMessages(['mail' => __('servicedesk:mail.error.decided')]);
    }

    /** What broke and where. Never its own text: an error of the database holds the words of the mail. */
    public static function tell(Throwable $e): void
    {
        report(new RuntimeException(sprintf('A mail for the service desk could not be read: %s in %s:%d', $e::class, basename($e->getFile()), $e->getLine())));
    }
}
