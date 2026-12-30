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
use App\Privacy\PeopleData;
use Illuminate\Database\Eloquent\Builder;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Crm\Contracts\ContactDirectory;
use Modules\Work\Contracts\Tasks;

/**
 * What the service desk holds about somebody of a customer, handed out and erased (S-1982). Asked by the account
 * (PersonalRequests) and by the address (ContactRequests); both read and remove the same.
 */
final readonly class CustomerWords
{
    public function __construct(private CompanyDirectory $companies, private MessageFiles $files, private Tasks $tasks, private Robot $robot, private History $history, private PortalAccounts $accounts, private ContactDirectory $contacts) {}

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
        $this->wipe(ServiceMessage::query()->where('author_id', $person->id), ServiceRequest::query()->where('requester_id', $person->id));
    }

    /**
     * Everything of a customer that is erased as a whole: a prospect whose time is over. Its contacts are gone already,
     * so mails are found by the requests. Who also works for another customer keeps the account, and what is there.
     */
    public function forgetCompany(string $companyId, ?User $by): void
    {
        $people = PortalAccount::query()->where('company_id', $companyId)->pluck('user_id')->unique();
        $this->accounts->closeAll($companyId, $by);
        $requests = ServiceRequest::query()->where('company_id', $companyId);
        $this->wipe(ServiceMessage::query()->where('side', 'customer')->whereIn('service_request_id', (clone $requests)->select('id')), clone $requests);

        $mails = ServiceMail::query()->whereIn('service_request_id', (clone $requests)->select('id'));
        $addresses = (clone $mails)->where('recipient', '!=', '')->get()->map(fn (ServiceMail $m): string => $m->recipient)->unique();
        (clone $mails)->where('status', 'queued')->update(['status' => 'failed']);
        $mails->update(['recipient' => '']);
        MailStop::query()->whereIn('service_request_id', $requests->select('id'))->delete();

        foreach (User::query()->whereIn('id', $people)->get() as $person) {
            if (! $this->knownBesides($person, $companyId)) {
                app(PeopleData::class)->removeContact($person, $by);
            }
        }
        foreach ($addresses as $address) {
            // An account that goes on elsewhere keeps its wishes.
            if (OneAddress::rows(User::query()->where('user_type', UserType::Portal)->whereNull('deactivated_at'), 'email', mb_strtolower($address))->isEmpty()) {
                $this->forgetStops($address);
            }
        }
    }

    /** Whether another customer still has something of the person: access, the contact, or a request that was not erased. */
    private function knownBesides(User $person, string $companyId): bool
    {
        $ties = PortalAccount::query()->where('user_id', $person->id)->where('company_id', '!=', $companyId)->get();

        return $ties->contains(fn (PortalAccount $t): bool => $t->closed_at === null || $this->contacts->find($t->contact_id) !== null)
            || ServiceRequest::query()->where('requester_id', $person->id)->where('company_id', '!=', $companyId)->get()->contains(fn (ServiceRequest $r): bool => $r->subject !== $r->neutral());
    }

    /**
     * @param  Builder<ServiceMessage>  $messages
     * @param  Builder<ServiceRequest>  $requests
     */
    private function wipe(Builder $messages, Builder $requests): void
    {
        $touched = [];
        foreach ($messages->get() as $message) {
            $this->files->remove($message, null);
            $message->update(['body' => null, 'author_name' => null, 'removed_at' => $message->removed_at ?? now()]);
            $touched[$message->service_request_id] = true;
        }
        foreach ($requests->get() as $request) {
            // Also a task that was deleted and replaced by another one.
            $placed = ServiceEvent::query()->where('service_request_id', $request->id)->where('kind', 'placed')->get()->map(fn (ServiceEvent $e): mixed => $e->data['issue_id'] ?? null)->all();
            foreach (array_unique(array_filter([$request->issue_id, ...$placed], is_string(...))) as $task) {
                $this->tasks->forget($task, $request->subject, $request->neutral(), $this->robot->account(), $request->label());
            }
            $request->update(['subject' => $request->neutral(), 'answers' => null, 'requester_name' => null]);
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
        $this->forgetStops($email);
    }

    /** A wish not to get mails goes only when nobody can write to the address any more: while a contact has it, it counts. */
    private function forgetStops(string $email): void
    {
        if ($this->contacts->withAddress($email) === []) {
            MailStop::query()->whereKey(OneAddress::rows(MailStop::query(), 'recipient', mb_strtolower($email))->modelKeys())->delete();
        }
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
