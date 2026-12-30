<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Audit\AuditLog;
use App\Authorization\UserType;
use App\I18n\TenantLanguages;
use App\Models\User;
use App\SharedLinks\ExternalSharing;
use App\Support\Lists;
use App\Tenancy\PlanLimit;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Crm\Contracts\ContactDirectory;
use Modules\ServiceDesk\Contracts\PortalCustomers;

/**
 * What becomes of an idea, and who hears of it (S-2072). Two texts with two names: the answer everybody who asked
 * reads, and the internal note that stays with those who decide. The caller checks the permissions.
 *
 * @phpstan-type Contact array{id: string, name: string, company: string, reachable: bool, voted: bool, ended: bool, untitled: bool}
 */
final class IdeaAnswers
{
    public function __construct(private readonly Ideas $ideas, private readonly Access $access, private readonly History $history, private readonly AuditLog $audit, private readonly CompanyDirectory $companies, private readonly ContactDirectory $contacts, private readonly TenantLanguages $languages, private readonly TenantContext $context, private readonly ExternalSharing $sharing, private readonly PlanLimit $limit, private readonly PortalCustomers $portal) {}

    /**
     * Who hears of a decision: people of the company by a notice, contacts who asked by mail when they are chosen.
     *
     * @return array{people: list<string>, contacts: list<Contact>} names; no contacts for who may not see customers
     */
    public function audience(Idea $idea, User $user): array
    {
        $people = array_values($this->access->names($this->people($idea, $user)));
        sort($people);
        if (! $this->ideas->seesCustomers($user)) {
            return ['people' => $people, 'contacts' => []];
        }
        $contacts = [];
        foreach ($this->asking($idea) as $id => $contact) {
            $contacts[] = ['id' => (string) $id, 'name' => $contact['name'], 'company' => $contact['company'], 'reachable' => $contact['email'] !== null && ! $contact['ended'] && $contact['title'] !== null, 'voted' => $contact['voted'], 'ended' => $contact['ended'], 'untitled' => $contact['title'] === null];
        }

        return ['people' => $people, 'contacts' => $contacts];
    }

    /**
     * @param  list<string>  $contactIds  contacts who asked and get the answer by mail
     * @return array{people: int, mails: int} how many are told
     */
    public function decide(Product $product, Idea $idea, string $state, ?string $answer, ?string $note, array $contactIds, User $actor): array
    {
        if ($state === 'declined' && $answer === null) {
            throw ValidationException::withMessages(['answer' => __('product:errors.answer')]);
        }
        $to = $this->addresses($idea, $contactIds, $actor);

        return DB::transaction(function () use ($product, $idea, $state, $answer, $note, $to, $actor): array {
            $idea = Idea::query()->lockForUpdate()->findOrFail($idea->id);
            $to = self::news($idea, $state, $answer, $to);
            $news = $idea->state !== $state || ($idea->answer !== $answer && $answer !== null);
            $changed = $idea->state !== $state || $idea->answer !== $answer;
            $idea->fill(['state' => $state, 'answer' => $answer, 'internal_note' => $note]);
            // That a note was written is not in the history: everybody who sees the product reads it.
            $this->history->save('idea', $idea, ['state', 'answer'], $actor);
            if ($changed || $to !== []) {
                // Never the title: the log keeps it when the customer who wrote it is erased.
                $this->audit->record('product.idea_changed', $idea, ['state' => $state, 'product' => $product->key, 'mails' => (string) count($to)], $actor);
            }
            $people = $news ? $this->people($idea, $actor) : [];
            if ($people !== []) {
                TellOfIdea::dispatch($this->context->id(), $people, $idea->id, $state, $actor->name);
            }
            foreach ($to as $email => $how) {
                $mail = IdeaMail::query()->create(['idea_id' => $idea->id, 'recipient' => $email, 'title' => $how['title'], 'locale' => $how['locale'], 'state' => $state, 'answer' => $answer, 'actor_id' => $actor->id]);
                SendIdeaMail::dispatch($this->context->id(), $mail->id);
            }

            return ['people' => count($people), 'mails' => count($to)];
        }, 3);
    }

    /**
     * Who has this answer already as the last one does not get it again.
     *
     * @param  array<string, array{title: string, locale: string}>  $to
     * @return array<string, array{title: string, locale: string}>
     */
    private static function news(Idea $idea, string $state, ?string $answer, array $to): array
    {
        $last = $to === [] ? [] : IdeaMail::query()->where('idea_id', $idea->id)->whereIn('status', ['queued', 'sent'])->oldest('id')->get()->keyBy('recipient')->all();

        return array_filter($to, fn (string $email): bool => ! isset($last[$email]) || $last[$email]->state !== $state || $last[$email]->answer !== $answer, ARRAY_FILTER_USE_KEY);
    }

    /** @return list<array{to: string, state: string, at: string, status: string}> mails of an idea, the last first; for who may see customers */
    public function mails(Idea $idea, User $user): array
    {
        return $this->ideas->seesCustomers($user) ? array_values(IdeaMail::query()->where('idea_id', $idea->id)->latest('id')->limit(100)->get()->map(fn (IdeaMail $m): array => ['to' => $m->recipient, 'state' => $m->state, 'at' => $m->created_at->toIso8601String(), 'status' => $m->status])->all()) : [];
    }

    /** @return list<string> who suggested it or voted, but not who decides now; accounts of customers get no notice of the program */
    private function people(Idea $idea, User $actor): array
    {
        $ids = array_diff(array_unique([$idea->author_id, ...Lists::strings(IdeaVote::query()->where('idea_id', $idea->id)->pluck('user_id'))]), [$actor->id]);

        return Lists::strings(User::query()->whereIn('id', $ids)->whereNull('deactivated_at')->where('user_type', '!=', UserType::Portal)->pluck('id'));
    }

    /** @return array<string, array{name: string, company: string, company_id: string, email: string|null, voted: bool, ended: bool, title: string|null}> contacts who asked, then those who voted in the portal, each once */
    private function asking(Idea $idea): array
    {
        $found = [];
        $requests = IdeaRequest::query()->where('idea_id', $idea->id)->whereNotNull('contact_id')->orderBy('id')->get();
        $all = [...$requests->all(), ...Ideas::voters($idea, $requests)];
        $companies = $this->companies->names(Lists::strings(array_unique(array_map(fn (IdeaRequest|IdeaVote $r): ?string => $r->company_id, $all))));
        foreach ($all as $request) {
            $voted = $request instanceof IdeaVote;
            // Whoever knew it only while it was shown to all hears nothing of it afterwards.
            if ($voted && ! $idea->outside && $request->company_id !== $idea->company_id) {
                continue;
            }
            $contact = $request->contact_id === null ? null : $this->contacts->find($request->contact_id);
            if ($contact !== null) {
                $company = (string) $request->company_id;
                $found[$contact['id']] = ['name' => $contact['name'], 'company' => $companies[$company] ?? '', 'company_id' => $company, 'email' => $contact['email'], 'voted' => $voted, 'title' => $idea->titleFor($company, $voted), 'ended' => $this->portal->ended($company, $contact['id'], (string) $contact['email'])];
            }
        }

        return $found;
    }

    /**
     * @param  list<string>  $contactIds
     * @return array<string, array{title: string, locale: string}> by address: the title they may read and the language of the customer; an address of two contacts once
     */
    private function addresses(Idea $idea, array $contactIds, User $actor): array
    {
        if ($contactIds === []) {
            return [];
        }
        abort_unless($this->ideas->seesCustomers($actor), 403);
        $asking = $this->asking($idea);
        $to = [];
        foreach ($contactIds as $id) {
            $contact = $asking[$id] ?? null;
            if ($contact === null || $contact['email'] === null || $contact['ended'] || $contact['title'] === null) {
                throw ValidationException::withMessages(['contacts' => __('product:errors.contacts')]);
            }
            // Two contacts with one address, at two customers: the title for outside.
            if (! isset($to[$contact['email']]) || $contact['title'] !== $idea->title) {
                $to[$contact['email']] = ['title' => $contact['title'], 'locale' => $this->languages->official($this->companies->billing($contact['company_id'], Access::today())['document_locale'] ?? null)];
            }
        }
        $this->sharing->ensure(array_map(strval(...), array_keys($to)), 'idea_answer', $actor, 'contacts');
        $this->limit->ensureMails('contacts', count($to));

        return $to;
    }
}
