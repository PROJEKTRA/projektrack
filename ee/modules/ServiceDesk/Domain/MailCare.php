<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\EinvoiceInbound\Contracts\WholeMail;

/** Mails that did not arrive, and requests that get too many (S-1902). */
final readonly class MailCare
{
    /** So many mails for one request in so many minutes are machines. */
    private const int FLOOD = 10;

    private const int MINUTES = 10;

    public function __construct(private History $history, private Notices $notices, private AuditLog $audit) {}

    /** A mail server says that a mail of ours did not arrive. Its address gets nothing more until somebody confirms it. */
    public function returned(WholeMail $notice): ?string
    {
        // Delayed, delivered or passed on: only what failed did not arrive.
        if (preg_match('/^Action:/mi', $notice->returned) === 1 && preg_match('/^Action:\s*failed/mi', $notice->returned) !== 1) {
            return null;
        }
        $mail = MailThread::find([...$notice->answersTo, $notice->returned, $notice->text])[1];
        if ($mail === null || $mail->status === 'bounced' || $mail->recipient === '') {
            return $mail?->service_request_id;
        }
        DB::transaction(function () use ($mail): void {
            $mail->update(['status' => 'bounced']);
            MailStops::stop($mail->recipient, kind: MailStops::BOUNCED);
            $this->history->add(ServiceRequest::query()->findOrFail($mail->service_request_id), 'undelivered');
        });

        return $mail->service_request_id;
    }

    public function confirm(ServiceRequest $request, string $address, User $by): void
    {
        DB::transaction(function () use ($request, $address, $by): void {
            if (MailStops::confirm($address) > 0) {
                $this->history->add($request, 'mails_confirmed', $by);
                $this->audit->record('servicedesk.mails_confirmed', $request, [], $by);
            }
        });
    }

    /** One more mail came for this request. When it are too many, no automatic mail leaves for an hour, and who works on it hears of it once. */
    public function counted(ServiceRequest $request): void
    {
        $count = InboundMail::query()->where('service_request_id', $request->id)->whereIn('status', ['message', 'machine', 'request'])->where('created_at', '>', now()->subMinutes(self::MINUTES))->count();
        if ($count < self::FLOOD) {
            return;
        }
        // Only whoever changes the row tells.
        $paused = ServiceRequest::query()->whereKey($request->id)->where(fn ($q) => $q->whereNull('mails_paused_until')->orWhere('mails_paused_until', '<=', now()))->update(['mails_paused_until' => now()->addHour()]);
        if ($paused === 1) {
            $this->history->add($request, 'mails_paused');
            $this->notices->flood($request->refresh());
        }
    }
}
