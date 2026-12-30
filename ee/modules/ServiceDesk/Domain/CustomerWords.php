<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Authorization\UserType;
use App\Models\StoredFile;
use App\Models\User;
use App\Privacy\Mentions;
use App\Privacy\OneAddress;
use App\Tenancy\TenantContext;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Work\Contracts\Tasks;

/**
 * What the service desk holds about somebody of a customer, handed out and erased (S-1982). Asked by the account
 * (PersonalRequests) and by the address (ContactRequests); both read and remove the same.
 */
final readonly class CustomerWords
{
    public function __construct(private CompanyDirectory $companies, private MessageFiles $files, private Tasks $tasks, private Robot $robot, private History $history, private PortalAccounts $accounts, private IncomingMails $mails) {}

    /**
     * Everything the person asked, wrote, sent and chose.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function of(User $person): array
    {
        $requests = ServiceRequest::query()->where('requester_id', $person->id)->orderBy('number')->get();
        $messages = ServiceMessage::query()->where('author_id', $person->id)->with('files')->orderBy('id')->get();
        $labels = ServiceRequest::query()->whereIn('id', $messages->pluck('service_request_id')->unique()->values())->get()->mapWithKeys(fn (ServiceRequest $r): array => [$r->id => $r->label()])->all();
        $ties = PortalAccount::query()->where('user_id', $person->id)->orderBy('id')->get();
        $names = $this->companies->names(array_values(array_unique([...$requests->map(fn (ServiceRequest $r): string => $r->company_id)->all(), ...$ties->map(fn (PortalAccount $t): string => $t->company_id)->all()])));
        $files = [];
        foreach ($messages as $message) {
            foreach ($message->files as $file) {
                $files[] = ['request' => $labels[$message->service_request_id] ?? null, 'at' => $message->written_at->toIso8601ZuluString(), 'name' => $file->original_name, 'bytes' => $file->size_bytes];
            }
        }

        return [
            'accounts' => array_values($ties->map(fn (PortalAccount $t): array => [
                'customer' => $names[$t->company_id] ?? null, 'name' => $person->name, 'email' => $person->email, 'language' => $person->locale, 'sees_all_requests' => $t->sees_all,
                'invited_at' => $t->invited_at->toIso8601ZuluString(), 'confirmed_at' => $t->confirmed_at?->toIso8601ZuluString(), 'closed_at' => $t->closed_at?->toIso8601ZuluString(),
            ])->all()),
            'requests' => array_values($requests->map(fn (ServiceRequest $r): array => [
                'number' => $r->label(), 'customer' => $names[$r->company_id] ?? null, 'at' => $r->arrived_at->toIso8601ZuluString(), 'solved_at' => $r->solved_at?->toIso8601ZuluString(), 'subject' => $r->subject,
                'answers' => array_map(fn (array $a): array => ['question' => $a['label'], 'answer' => $a['value']], $r->answers ?? []),
            ])->all()),
            'messages' => array_values($messages->map(fn (ServiceMessage $m): array => ['request' => $labels[$m->service_request_id] ?? null, 'at' => $m->written_at->toIso8601ZuluString(), 'text' => $m->body])->all()),
            'files' => $files,
        ];
    }

    /**
     * Mails to an address and those it does not want, and what came from it by mail without an account (S-1901).
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function mailsTo(string $email): array
    {
        $mails = OneAddress::rows(ServiceMail::query(), 'recipient', mb_strtolower($email));
        $stops = OneAddress::rows(MailStop::query(), 'recipient', mb_strtolower($email));
        $labels = ServiceRequest::query()->whereIn('id', [...$mails->pluck('service_request_id'), ...$stops->pluck('service_request_id')])->get()->mapWithKeys(fn (ServiceRequest $r): array => [$r->id => $r->label()])->all();

        return [
            'mails' => array_values($mails->map(fn (ServiceMail $m): array => ['request' => $labels[$m->service_request_id] ?? null, 'kind' => $m->kind, 'at' => $m->created_at?->toIso8601ZuluString(), 'status' => $m->status])->all()),
            'unwanted_mails' => array_values($stops->map(fn (MailStop $s): array => ['kind' => $s->kind ?: null, 'request' => $labels[$s->service_request_id] ?? null])->all()),
            ...$this->byMail(mb_strtolower($email)),
        ];
    }

    /**
     * Named apart from what an account wrote, so that neither hides the other in the file.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function byMail(string $email): array
    {
        $requests = OneAddress::rows(ServiceRequest::query()->whereNull('requester_id'), 'requester_email', $email);
        $messages = OneAddress::rows(ServiceMessage::query()->whereNull('author_id')->with('files'), 'author_email', $email);
        $labels = ServiceRequest::query()->whereIn('id', $messages->pluck('service_request_id')->unique()->values())->get()->mapWithKeys(fn (ServiceRequest $r): array => [$r->id => $r->label()])->all();
        $files = fn (ServiceMessage|InboundMail $of): array => array_values($of->files->map(fn (StoredFile $f): array => ['name' => $f->original_name, 'bytes' => $f->size_bytes])->all());

        return [
            'requests_by_mail' => array_values($requests->map(fn (ServiceRequest $r): array => ['number' => $r->label(), 'name' => $r->requester_name, 'at' => $r->arrived_at->toIso8601ZuluString(), 'solved_at' => $r->solved_at?->toIso8601ZuluString(), 'subject' => $r->subject])->all()),
            'messages_by_mail' => array_values($messages->map(fn (ServiceMessage $m): array => ['request' => $labels[$m->service_request_id] ?? null, 'at' => $m->written_at->toIso8601ZuluString(), 'text' => $m->body, 'earlier_text' => $m->quoted, 'files' => $files($m)])->all()),
            'incoming_mails' => array_values(OneAddress::rows(InboundMail::query()->with('files'), 'email', $email)->map(fn (InboundMail $m): array => ['at' => $m->arrived_at->toIso8601ZuluString(), 'status' => $m->status, 'name' => $m->sender, 'subject' => $m->subject, 'text' => $m->body, 'files' => $files($m)])->all()),
            'blocked' => array_values(OneAddress::rows(BlockedSender::query(), 'email', $email)->map(fn (BlockedSender $b): array => ['email' => $b->email, 'at' => $b->created_at?->toIso8601ZuluString()])->all()),
        ];
    }

    /** Subject, answers, messages and files of a customer go. That a request existed, its times and the work on it stay. */
    public function forget(User $person): void
    {
        $this->forgetMails($person->email);
        if ($person->user_type !== UserType::Portal) {
            // What staff write to a customer is a word of the company.
            return;
        }
        $this->accounts->personLeft($person, null);
        $touched = [];
        foreach (ServiceMessage::query()->where('author_id', $person->id)->get() as $message) {
            $this->empty($message, false);
            $touched[$message->service_request_id] = true;
        }
        foreach (ServiceRequest::query()->where('requester_id', $person->id)->get() as $request) {
            $this->neutral($request, false);
            $touched[$request->id] = true;
        }
        foreach (ServiceRequest::query()->whereIn('id', array_keys($touched))->get() as $request) {
            $this->history->add($request, 'text_removed', null);
        }
    }

    public function forgetMails(string $email): void
    {
        $mails = OneAddress::rows(ServiceMail::query(), 'recipient', mb_strtolower($email))->modelKeys();
        ServiceMail::query()->whereKey($mails)->where('status', 'queued')->update(['status' => 'failed']);
        ServiceMail::query()->whereKey($mails)->update(['recipient' => '']);
        // Without its address nobody writes to the person: a wish not to get mails has nothing left to stop.
        MailStop::query()->whereKey(OneAddress::rows(MailStop::query(), 'recipient', mb_strtolower($email))->modelKeys())->delete();
        BlockedSender::query()->whereKey(OneAddress::rows(BlockedSender::query(), 'email', mb_strtolower($email))->modelKeys())->delete();
        $this->forgetByMail(mb_strtolower($email));
    }

    /** What came from the address by mail, in requests and among those that wait. That a mail was there stays, so that it is not read again. */
    private function forgetByMail(string $email): void
    {
        $touched = [];
        foreach (OneAddress::rows(ServiceMessage::query()->whereNull('author_id'), 'author_email', $email) as $message) {
            $this->empty($message, true);
            $touched[$message->service_request_id] = true;
        }
        foreach (OneAddress::rows(ServiceRequest::query()->whereNull('requester_id'), 'requester_email', $email) as $request) {
            $this->neutral($request, true);
            $touched[$request->id] = true;
        }
        foreach (ServiceRequest::query()->whereIn('id', array_keys($touched))->get() as $request) {
            $this->history->add($request, 'text_removed', null);
        }
        foreach (OneAddress::rows(InboundMail::query(), 'email', $email) as $mail) {
            $this->mails->empty($mail);
        }
    }

    /** @param bool $named its writer has no account, so the name stands here */
    private function empty(ServiceMessage $message, bool $named): void
    {
        $this->files->remove($message, null);
        $message->update(['body' => null, 'quoted' => null, 'held_back' => null, 'mail_id' => null, 'author_email' => null, 'author_name' => $named ? $this->former() : null, 'removed_at' => $message->removed_at ?? now()]);
    }

    private function neutral(ServiceRequest $request, bool $named): void
    {
        $request->issue_id === null || $this->tasks->forget($request->issue_id, $request->subject, $request->neutral(), $this->robot->account());
        $request->update(['subject' => $request->neutral(), 'answers' => null, 'requester_email' => null, 'requester_name' => $named ? $this->former() : null]);
    }

    private function former(): string
    {
        return __('servicedesk:privacy.former', [], app(TenantContext::class)->current()->default_locale);
    }

    /** @return list<string> the same sentences for who wrote only by mail, and about mails that wait */
    public function warnings(string $email): array
    {
        $email = mb_strtolower($email);
        $all = OneAddress::rows(ServiceRequest::query()->whereNull('requester_id'), 'requester_email', $email);
        $written = OneAddress::rows(ServiceMessage::query()->whereNull('author_id'), 'author_email', $email)->pluck('service_request_id');
        $open = $this->labels($all->where('public_status', '!=', 'solved')->sortBy('number'));
        $goes = $this->labels(ServiceRequest::query()->whereIn('id', [...$all->modelKeys(), ...$written])->orderBy('number')->get());
        $waiting = OneAddress::rows(InboundMail::query()->whereIn('status', ['waiting', 'spam']), 'email', $email)->count();

        return [
            ...($open === '' ? [] : [__('servicedesk:privacy.open', ['numbers' => $open])]), ...($goes === '' ? [] : [__('servicedesk:privacy.goes', ['numbers' => $goes])]),
            ...($waiting === 0 ? [] : [__('servicedesk:privacy.mails_waiting', ['count' => $waiting])]),
        ];
    }

    /** @return list<string> sentences about what goes and what is not solved yet, for who decides */
    public function open(User $person): array
    {
        $open = $this->labels(ServiceRequest::query()->where('requester_id', $person->id)->where('public_status', '!=', 'solved')->orderBy('number')->get());

        return $open === '' ? [] : [__('servicedesk:privacy.open', ['numbers' => $open])];
    }

    /** @return list<string> */
    public function goes(User $person): array
    {
        $all = $this->labels(ServiceRequest::query()->where('requester_id', $person->id)->orWhereIn('id', ServiceMessage::query()->where('author_id', $person->id)->select('service_request_id'))->orderBy('number')->get());

        return $all === '' ? [] : [__('servicedesk:privacy.goes', ['numbers' => $all])];
    }

    /**
     * Messages of others that hold a part of the name or the address, among the requests of these customers. A person
     * reads them: a text cannot say whom it means.
     *
     * @param  list<string>  $companyIds
     * @return list<string>
     */
    public function quoted(User $person, array $companyIds): array
    {
        $found = [];
        $messages = ServiceMessage::query()->whereNotNull('body')->where(fn ($q) => $q->whereNull('author_id')->orWhere('author_id', '!=', $person->id))
            ->whereIn('service_request_id', ServiceRequest::query()->whereIn('company_id', $companyIds)->select('id'));
        foreach ($messages->lazyById(500) as $message) {
            if (Mentions::hinted("{$message->body}\n{$message->quoted}", $person)) {
                $found[$message->service_request_id] = true;
            }
        }
        $numbers = $this->labels(ServiceRequest::query()->whereIn('id', array_keys($found))->orderBy('number')->get());

        return $numbers === '' ? [] : [__('servicedesk:privacy.quoted', ['numbers' => $numbers])];
    }

    /** @param iterable<ServiceRequest> $requests */
    private function labels(iterable $requests): string
    {
        $labels = [];
        foreach ($requests as $request) {
            $labels[] = $request->label();
        }

        return implode(', ', $labels);
    }
}
