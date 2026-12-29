<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Authorization\UserType;
use App\Models\User;
use App\Privacy\Mentions;
use App\Privacy\OneAddress;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Work\Contracts\Tasks;

/**
 * What the service desk holds about somebody of a customer, handed out and erased (S-1982). Asked by the account
 * (PersonalRequests) and by the address (ContactRequests); both read and remove the same.
 */
final readonly class CustomerWords
{
    public function __construct(private CompanyDirectory $companies, private MessageFiles $files, private Tasks $tasks, private Robot $robot, private History $history, private PortalAccounts $accounts) {}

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
     * Mails to an address, and those it does not want.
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
            $this->files->remove($message, null);
            $message->update(['body' => null, 'removed_at' => $message->removed_at ?? now()]);
            $touched[$message->service_request_id] = true;
        }
        foreach (ServiceRequest::query()->where('requester_id', $person->id)->get() as $request) {
            $request->issue_id === null || $this->tasks->forget($request->issue_id, $request->subject, $request->neutral(), $this->robot->account());
            $request->update(['subject' => $request->neutral(), 'answers' => null]);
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
            if (Mentions::hinted((string) $message->body, $person)) {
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
