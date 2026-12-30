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
use App\Privacy\PeopleData;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Crm\Contracts\ContactDirectory;
use Modules\Work\Contracts\Tasks;

/**
 * What the service desk holds about somebody of a customer, handed out and erased (S-1982). Asked by the account
 * (PersonalRequests) and by the address (ContactRequests); both read and remove the same.
 */
final readonly class CustomerWords
{
    public function __construct(private CompanyDirectory $companies, private MessageFiles $files, private Tasks $tasks, private Robot $robot, private History $history, private PortalAccounts $accounts, private ContactDirectory $contacts, private IncomingMails $mails) {}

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
            'ratings' => self::ratings(ServiceRating::query()->where('user_id', $person->id)->orderBy('closed_at')->get()),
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
        // What the account with this address wrote stands under the account; what is under another account was written by this address all the same.
        $own = self::accounts($email);
        $requests = OneAddress::rows(ServiceRequest::query(), 'requester_email', $email)->whereNotIn('requester_id', $own);
        $messages = OneAddress::rows(ServiceMessage::query()->with('files'), 'author_email', $email)->whereNotIn('author_id', $own);
        $labels = ServiceRequest::query()->whereIn('id', $messages->pluck('service_request_id')->unique()->values())->get()->mapWithKeys(fn (ServiceRequest $r): array => [$r->id => $r->label()])->all();
        $files = fn (ServiceMessage|InboundMail $of): array => array_values($of->files->map(fn (StoredFile $f): array => ['name' => $f->original_name, 'bytes' => $f->size_bytes])->all());

        return [
            'ratings_by_mail' => self::ratings(OneAddress::rows(ServiceRating::query(), 'email', $email)->whereNotIn('user_id', $own)),
            'requests_by_mail' => array_values($requests->map(fn (ServiceRequest $r): array => ['number' => $r->label(), 'name' => $r->requester_name, 'at' => $r->arrived_at->toIso8601ZuluString(), 'solved_at' => $r->solved_at?->toIso8601ZuluString(), 'subject' => $r->subject])->all()),
            'messages_by_mail' => array_values($messages->map(fn (ServiceMessage $m): array => ['request' => $labels[$m->service_request_id] ?? null, 'at' => $m->written_at->toIso8601ZuluString(), 'text' => $m->body, 'earlier_text' => $m->quoted, 'files' => $files($m)])->all()),
            'incoming_mails' => array_values(OneAddress::rows(InboundMail::query()->with('files'), 'email', $email)->map(fn (InboundMail $m): array => ['at' => $m->arrived_at->toIso8601ZuluString(), 'status' => $m->status, 'name' => $m->sender, 'subject' => $m->subject, 'text' => $m->body, 'files' => $files($m)])->all()),
            'blocked' => array_values(OneAddress::rows(BlockedSender::query(), 'email', $email)->map(fn (BlockedSender $b): array => ['email' => $b->email, 'at' => $b->created_at?->toIso8601ZuluString()])->all()),
        ];
    }

    /**
     * @param  Collection<int, ServiceRating>  $ratings
     * @return list<array<string, mixed>>
     */
    private static function ratings(Collection $ratings): array
    {
        return array_values($ratings->map(fn (ServiceRating $r): array => ['request' => ServiceRequest::query()->find($r->service_request_id)?->label(), 'asked_at' => $r->asked_at?->toIso8601ZuluString(), 'answered_at' => $r->answered_at?->toIso8601ZuluString(), 'score' => $r->score, 'comment' => $r->comment])->all());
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
        // Asked under another address the account had then.
        self::forgetRatings(ServiceRating::query()->where('user_id', $person->id));
        $this->wipe(ServiceMessage::query()->where('author_id', $person->id), ServiceRequest::query()->where('requester_id', $person->id));
    }

    /**
     * Everything of a customer that is erased as a whole: a prospect whose time is over. Its contacts are gone already.
     * Who also works for another customer keeps the account, and what is there.
     *
     * @param  list<string>  $emails  addresses of those contacts
     */
    public function forgetCompany(string $companyId, ?User $by, array $emails): void
    {
        $this->holdMails();
        $people = PortalAccount::query()->where('company_id', $companyId)->pluck('user_id')->unique();
        $this->accounts->closeAll($companyId, $by);
        $requests = ServiceRequest::query()->whereIn('id', ServiceRequest::query()->where('company_id', $companyId)->lockForUpdate()->pluck('id')->all());
        $mails = ServiceMail::query()->whereIn('service_request_id', (clone $requests)->select('id'));
        $words = ServiceMessage::query()->where('side', 'customer')->whereIn('service_request_id', (clone $requests)->select('id'));
        $addresses = array_unique(array_map(mb_strtolower(...), array_filter([...$emails, ...(clone $mails)->pluck('recipient'), ...(clone $requests)->get()->pluck('requester_email'), ...(clone $words)->get()->pluck('author_email')], fn (mixed $e): bool => is_string($e) && $e !== '')));
        $this->wipe($words, clone $requests);

        (clone $mails)->where('status', 'queued')->update(['status' => 'failed']);
        $mails->update(['recipient' => '']);
        self::forgetRatings(ServiceRating::query()->whereIn('service_request_id', (clone $requests)->select('id')));
        MailStop::query()->whereIn('service_request_id', (clone $requests)->select('id'))->delete();
        // Mails that became a request or name one: their words and the address in the log.
        InboundMail::query()->whereIn('service_request_id', $requests->select('id'))->lockForUpdate()->get()->each($this->mails->empty(...));

        foreach (User::query()->whereIn('id', $people)->get() as $person) {
            if (! $this->knownBesides($person, $companyId)) {
                app(PeopleData::class)->removeContact($person, $by);
            }
        }
        foreach ($addresses as $address) {
            // An account or a contact that goes on elsewhere keeps its wishes, and its mails that wait.
            if ($this->contacts->withAddress($address) === [] && OneAddress::rows(User::query()->where('user_type', UserType::Portal)->whereNull('deactivated_at'), 'email', $address)->isEmpty()) {
                $this->forgetStops($address);
                OneAddress::rows(InboundMail::query()->whereIn('status', ['waiting', 'spam', 'unreadable'])->lockForUpdate(), 'email', $address)->each($this->mails->empty(...));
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
        foreach ($messages->lockForUpdate()->get() as $message) {
            $this->empty($message);
            $touched[$message->service_request_id] = true;
        }
        foreach ($requests->lockForUpdate()->get() as $request) {
            $this->neutral($request);
            $touched[$request->id] = true;
        }
        foreach (ServiceRequest::query()->whereIn('id', array_keys($touched))->get() as $request) {
            Sorting::forget($request->id);
            $this->history->add($request, 'text_removed', null);
        }
    }

    public function forgetMails(string $email): void
    {
        $this->holdMails();
        $mails = OneAddress::rows(ServiceMail::query(), 'recipient', mb_strtolower($email))->modelKeys();
        ServiceMail::query()->whereKey($mails)->where('status', 'queued')->update(['status' => 'failed']);
        ServiceMail::query()->whereKey($mails)->update(['recipient' => '']);
        self::forgetRatings(ServiceRating::query()->whereKey(OneAddress::rows(ServiceRating::query()->lockForUpdate(), 'email', mb_strtolower($email))->modelKeys()));
        $this->forgetStops($email);
        $this->forgetByMail(mb_strtolower($email));
    }

    /**
     * How many of five it was stays: a number about the request, of nobody any more.
     *
     * @param  Builder<ServiceRating>  $ratings
     */
    private static function forgetRatings(Builder $ratings): void
    {
        $ratings->update(['comment' => null, 'email' => '', 'contact_id' => null, 'user_id' => null]);
    }

    /** What came from the address by mail, in requests and among those that wait. That a mail was there stays, so that it is not read again. */
    private function forgetByMail(string $email): void
    {
        // Whoever stands there as the author: the address is the one that wrote it.
        $messages = OneAddress::rows(ServiceMessage::query()->lockForUpdate(), 'author_email', $email)->modelKeys();
        $requests = OneAddress::rows(ServiceRequest::query()->lockForUpdate(), 'requester_email', $email)->modelKeys();
        $this->wipe(ServiceMessage::query()->whereKey($messages), ServiceRequest::query()->whereKey($requests));
        foreach (OneAddress::rows(InboundMail::query()->lockForUpdate(), 'email', $email) as $mail) {
            $this->mails->empty($mail);
        }
    }

    /** A mail that is on its way right now is waited for, and none is taken in until this is done. Runs in the transaction of the erasure. */
    private function holdMails(): void
    {
        User::query()->whereKey($this->robot->find()?->id)->lockForUpdate()->first();
    }

    /** @return list<string> accounts with this address */
    private static function accounts(string $email): array
    {
        return array_values(OneAddress::rows(User::query(), 'email', $email)->map(fn (User $u): string => $u->id)->all());
    }

    /** The name goes too: where there is none, the page says that it was a contact. */
    private function empty(ServiceMessage $message): void
    {
        $this->files->remove($message, null);
        $message->update(['body' => null, 'quoted' => null, 'held_back' => null, 'mail_id' => null, 'author_email' => null, 'author_name' => null, 'removed_at' => $message->removed_at ?? now()]);
    }

    private function neutral(ServiceRequest $request): void
    {
        // Also a task that was deleted and replaced by another one.
        $placed = ServiceEvent::query()->where('service_request_id', $request->id)->where('kind', 'placed')->get()->map(fn (ServiceEvent $e): mixed => $e->data['issue_id'] ?? null)->all();
        foreach (array_unique(array_filter([$request->issue_id, ...$placed], is_string(...))) as $task) {
            $this->tasks->forget($task, $request->subject, $request->neutral(), $this->robot->account(), $request->label());
        }
        $request->update(['subject' => $request->neutral(), 'answers' => null, 'requester_email' => null, 'requester_name' => null]);
    }

    /** @return list<string> requests by mail of an address that are not solved yet, besides those of its account */
    public function openByMail(string $email): array
    {
        $email = mb_strtolower($email);
        $open = $this->labels(OneAddress::rows(ServiceRequest::query(), 'requester_email', $email)->whereNotIn('requester_id', self::accounts($email))->where('public_status', '!=', 'solved')->sortBy('number'));

        return $open === '' ? [] : [__('servicedesk:privacy.open', ['numbers' => $open])];
    }

    /** @return list<string> what else goes of such an address, and how many of its mails wait */
    public function goesByMail(string $email): array
    {
        $email = mb_strtolower($email);
        $own = self::accounts($email);
        $asked = OneAddress::rows(ServiceRequest::query(), 'requester_email', $email);
        $written = OneAddress::rows(ServiceMessage::query(), 'author_email', $email);
        $goes = $this->labels(ServiceRequest::query()->whereIn('id', [...$asked->whereNotIn('requester_id', $own)->modelKeys(), ...$written->whereNotIn('author_id', $own)->pluck('service_request_id')])->orderBy('number')->get());
        $waiting = OneAddress::rows(InboundMail::query()->whereIn('status', ['waiting', 'spam']), 'email', $email)->count();

        return [...($goes === '' ? [] : [__('servicedesk:privacy.goes', ['numbers' => $goes])]), ...($waiting === 0 ? [] : [__('servicedesk:privacy.mails_waiting', ['count' => $waiting])]),
            // Nothing is ever deleted there by the program.
            ...($asked->isEmpty() && $written->isEmpty() && $waiting === 0 ? [] : [__('servicedesk:privacy.mailbox')])];
    }

    /** A wish not to get mails, and a block of the address, go only when nobody can write to the address any more: while a contact has it, it counts. */
    private function forgetStops(string $email): void
    {
        if ($this->contacts->withAddress($email) === []) {
            MailStop::query()->whereKey(OneAddress::rows(MailStop::query(), 'recipient', mb_strtolower($email))->modelKeys())->delete();
            BlockedSender::query()->whereKey(OneAddress::rows(BlockedSender::query(), 'email', mb_strtolower($email))->modelKeys())->delete();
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
