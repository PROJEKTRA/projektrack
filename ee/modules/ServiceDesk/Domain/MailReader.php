<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Models\StoredFile;
use App\Models\User;
use Modules\Crm\Contracts\CompanyDirectory;

/** Mails as staff see them who decide on them (S-1977). */
final readonly class MailReader
{
    private const int PER_PAGE = 50;

    public function __construct(private RequestReader $requests, private Senders $senders, private CompanyDirectory $companies) {}

    /** @return array{rows: list<array<string, mixed>>, page: int, pages: int, total: int} */
    public function page(string $show): array
    {
        $states = match ($show) {
            'spam' => ['spam'],
            'log' => ['request', 'message', 'machine', 'returned', 'gone'],
            'blocks' => [],
            default => ['waiting', 'unreadable'],
        };
        // Without the text: it can be long, and is read with the mail itself.
        $page = InboundMail::query()->select(['id', 'status', 'reason', 'email', 'sender', 'subject', 'mailbox_id', 'arrived_at'])->whereIn('status', $states)->orderByDesc('arrived_at')->orderByDesc('id')->paginate(self::PER_PAGE)->withQueryString();
        $names = ServiceMailbox::query()->pluck('name', 'id')->all();

        return ['rows' => array_values($page->getCollection()->map(fn (InboundMail $m): array => self::row($m, $names))->all()), 'page' => $page->currentPage(), 'pages' => $page->lastPage(), 'total' => $page->total()];
    }

    public function waiting(): int
    {
        return InboundMail::query()->whereIn('status', ['waiting', 'unreadable'])->count();
    }

    /** @return array<string, mixed> */
    public function details(InboundMail $mail, User $user): array
    {
        $open = $mail->undecided();
        $candidates = $open && $mail->email !== null ? $this->senders->contacts($mail->email) : [];
        $names = $this->companies->names(array_column($candidates, 'company_id'));
        $request = $mail->service_request_id === null ? null : ServiceRequest::query()->find($mail->service_request_id);

        return [
            ...self::row($mail, ServiceMailbox::query()->pluck('name', 'id')->all()), 'request' => $request !== null && $this->requests->sees($request, $user) ? $request->label() : null,
            'body' => (string) $mail->body, 'sender_check' => $mail->sender_check, 'domain' => $mail->email === null ? null : BlockedSender::domainOf($mail->email), 'held_back' => $mail->held_back ?? [],
            'removed_on' => $open ? $mail->created_at?->copy()->addDays(IncomingMails::KEEP_DAYS)->toIso8601String() : null,
            'files' => array_values($mail->files->filter(fn (StoredFile $f): bool => ! $f->isInfected())->map(MessageFiles::row(...))->all()),
            'candidates' => array_map(fn (array $c): array => [...$c, 'company' => $names[$c['company_id']] ?? ''], $candidates),
        ];
    }

    /** @return list<array{id: string, who: string, domain: bool, by: string|null, at: string|null}> */
    public function blocks(): array
    {
        $blocks = BlockedSender::query()->orderByDesc('id')->limit(1000)->get();
        $names = People::names($blocks->map(fn (BlockedSender $b): string => $b->blocked_by)->all());

        return array_values($blocks->map(fn (BlockedSender $b): array => ['id' => $b->id, 'who' => $b->email ?? (string) $b->domain, 'domain' => $b->domain !== null, 'by' => $names[$b->blocked_by] ?? null, 'at' => $b->created_at?->toIso8601String()])->all());
    }

    /**
     * @param  array<array-key, mixed>  $mailboxes
     * @return array{id: string, status: string, reason: string|null, email: string|null, sender: string, subject: string, mailbox: string|null, arrived_at: string}
     */
    private static function row(InboundMail $mail, array $mailboxes): array
    {
        $mailbox = $mailboxes[$mail->mailbox_id] ?? null;

        return ['id' => $mail->id, 'status' => $mail->status, 'reason' => $mail->reason, 'email' => $mail->email, 'sender' => (string) $mail->sender, 'subject' => (string) $mail->subject, 'mailbox' => is_string($mailbox) ? $mailbox : null, 'arrived_at' => $mail->arrived_at->toIso8601String()];
    }
}
