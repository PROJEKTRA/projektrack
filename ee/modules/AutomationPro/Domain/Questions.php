<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use App\Audit\AuditLog;
use App\Branding\Brand;
use App\I18n\Formats;
use App\I18n\RegionalFormat;
use App\I18n\Strings;
use App\I18n\TenantLanguages;
use App\Models\User;
use App\SharedLinks\ExternalSharing;
use App\SharedLinks\SharedLinks;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Crm\Contracts\ContactDirectory;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\ServiceDesk\Contracts\RequestCustomers;

/**
 * Questions to contacts of a customer (S-2000): whom a step may ask, and what they are shown. The answers belong to
 * the approval.
 *
 * @phpstan-import-type Step from Approval
 */
final class Questions
{
    /** Contacts one step can ask. */
    public const int MAX = 5;

    public function __construct(
        private readonly CompanyDirectory $companies, private readonly ContactDirectory $contacts, private readonly ProjectDirectory $projects,
        private readonly ExternalSharing $sharing, private readonly SharedLinks $links, private readonly AuditLog $audit,
        private readonly Strings $strings, private readonly TenantLanguages $languages, private readonly TenantContext $tenant, private readonly Brand $brand,
    ) {}

    /**
     * The contacts a step asks: those with these addresses, or who sent the request. Only contacts of the customer the
     * work is for, never somebody of the company, and only where the policy for sharing lets a mail go. Call it before
     * anything is saved: a refusal is in the audit log.
     *
     * @return list<string> their ids
     */
    public function contacts(string $to, ?string $type, ?string $itemId, ?string $projectId, User $as): array
    {
        $request = $type === 'work' && $itemId !== null && app()->bound(RequestCustomers::class) ? app(RequestCustomers::class)->of($itemId) : null;
        $company = $request['company_id'] ?? ($projectId === null ? null : $this->projects->projects([$projectId])[$projectId]['company_id'] ?? null);
        if ($company === null || ! $this->companies->isActive($company)) {
            throw ValidationException::withMessages(['to' => __('automation_pro:errors.no_customer')]);
        }
        $given = array_values(array_unique(array_filter(array_map(fn (string $a): string => mb_strtolower(trim($a)), explode(',', $to)), fn (string $a): bool => $a !== '')));
        if (count($given) > self::MAX) {
            throw ValidationException::withMessages(['to' => __('automation_pro:errors.many_contacts', ['limit' => self::MAX])]);
        }
        $found = [];
        $strangers = [];
        if ($given === []) {
            $contact = ($request['contact_id'] ?? null) === null ? null : $this->contacts->find($request['contact_id']);
            if ($contact === null || $contact['company_id'] !== $company || ($contact['email'] ?? '') === '') {
                throw ValidationException::withMessages(['to' => __('automation_pro:errors.no_contact')]);
            }
            $found[$contact['id']] = mb_strtolower((string) $contact['email']);
        }
        $known = $given === [] ? [] : $this->contacts->of($company);
        foreach ($given as $address) {
            $contact = array_find($known, fn (array $c): bool => $c['email'] !== null && mb_strtolower($c['email']) === $address);
            $contact === null ? $strangers[] = $address : $found[$contact['id']] = $address;
        }
        // A contact with the address of a colleague would let the company answer for its customer.
        $strangers = [...$strangers, ...array_filter($found, fn (string $a): bool => User::query()->whereRaw('lower(email) = ?', [$a])->where('user_type', '!=', 'portal')->exists())];
        if ($strangers !== []) {
            $this->audit->record('automation_pro.question_refused', null, ['count' => count($strangers), 'domains' => array_values(array_unique(array_map(fn (string $a): string => ExternalSharing::domainOf($a) ?? '', $strangers)))], $as);

            throw ValidationException::withMessages(['to' => __('automation_pro:errors.not_contact', ['addresses' => implode(', ', $strangers)])]);
        }
        $ended = array_filter($found, fn (string $a, string $id): bool => $this->ended($company, $id, $a), ARRAY_FILTER_USE_BOTH);
        if ($ended !== []) {
            throw ValidationException::withMessages(['to' => __('automation_pro:errors.access_ended', ['addresses' => implode(', ', $ended)])]);
        }
        $this->sharing->ensure(array_values($found), 'automation', $as, 'to');

        return array_keys($found);
    }

    /**
     * Asks the contacts of a step that are still there.
     *
     * @param  Step  $step
     * @return list<Question>
     */
    public function ask(Approval $approval, array $step): array
    {
        $asked = [];
        foreach ($step['to'] as $id) {
            $contact = $this->contacts->find($id);
            if ($contact === null || ($contact['email'] ?? '') === '' || ! $this->companies->isActive($contact['company_id']) || $this->ended($contact['company_id'], $id, (string) $contact['email'])) {
                continue;
            }
            $locale = $this->languages->official($this->companies->billing($contact['company_id'], now()->toDateString())['document_locale'] ?? null);
            $name = Formats::defaultFor($locale);
            $format = new RegionalFormat($name, $this->tenant->current()->timezone, Formats::datePattern($name));
            $until = $format->dateTime($approval->due_at);
            $shown = [
                'seller' => $this->brand->forCustomers()['name'], 'text' => $step['text'], 'until' => $this->strings->get('automation_pro:customer.until', ['time' => $until], $locale),
                'note' => $this->strings->get('automation_pro:customer.note', [], $locale), 'portal_note' => $this->strings->get('automation_pro:customer.portal_note', [], $locale),
            ];
            $asked[] = Question::query()->create([
                'approval_id' => $approval->id, 'attempt' => $approval->attempt, 'position' => $approval->position, 'company_id' => $contact['company_id'], 'contact_id' => $id, 'contact_name' => mb_substr($contact['name'], 0, 255),
                'recipient' => mb_strtolower((string) $contact['email']), 'locale' => $locale, 'shown' => $shown, 'shown_hash' => Question::hash($shown), 'mail_status' => 'queued',
            ]);
        }

        return $asked;
    }

    /** @return Builder<Question> those of the step that waits and can still be answered */
    public function waiting(Approval $approval): Builder
    {
        return Question::query()->where('approval_id', $approval->id)->where('attempt', $approval->attempt)->where('position', $approval->position)->whereNull('approved')->whereNull('ended_at');
    }

    /** Whether the approval waits for this answer now. */
    public function open(Question $question, Approval $approval): bool
    {
        return $approval->waits() && $question->approved === null && $question->ended_at === null && $question->attempt === $approval->attempt && $question->position === $approval->position;
    }

    /** Whether the contact is still one of this customer, with the address that was asked. */
    public function stands(Question $question): bool
    {
        $contact = $this->contacts->find($question->contact_id);

        return $contact !== null && $contact['company_id'] === $question->company_id && mb_strtolower((string) $contact['email']) === $question->recipient && $this->companies->isActive($question->company_id)
            && ! $this->ended($question->company_id, $question->contact_id, $question->recipient);
    }

    /** Whose access to the portal the company ended is not asked by mail either. */
    private function ended(string $companyId, string $contactId, string $address): bool
    {
        return app()->bound(RequestCustomers::class) && app(RequestCustomers::class)->ended($companyId, $contactId, $address);
    }

    /**
     * Name, address and words of the person go, and the links end; what was decided, when, and the hash of what was
     * shown stay.
     *
     * @param  Collection<int, Question>  $questions
     */
    public function erase(Collection $questions, string $former): void
    {
        foreach ($questions as $question) {
            $this->links->revokeAllFor(CustomerLink::TYPE, $question->id);
            $this->links->forgetRecipients(CustomerLink::TYPE, $question->id);
            // The one change an answer takes: of whom it is, never what it says.
            $question->approved === null ? $question->delete()
                : $question->updateQuietly(['contact_name' => $former, 'recipient' => '', 'name' => $former, 'comment' => null, 'ip_prefix' => null, 'browser' => null]);
        }
    }

    /** Nobody can answer it any more, and its link ends. */
    public function end(Question $question): void
    {
        $question->update(['ended_at' => now(), ...($question->mail_status === 'queued' ? ['mail_status' => 'failed'] : [])]);
        $this->links->revokeAllFor(CustomerLink::TYPE, $question->id);
    }

    /** What the page says beside the question. */
    public function state(Question $question, Approval $approval): string
    {
        if ($question->approved !== null && $question->decided_at !== null) {
            $name = Formats::defaultFor($question->locale);

            return $this->say($question, $question->approved ? 'approved' : 'refused', ['name' => (string) $question->name, 'time' => new RegionalFormat($name, $this->tenant->current()->timezone, Formats::datePattern($name))->dateTime($question->decided_at)]);
        }

        return match (true) {
            $this->open($question, $approval) => '',
            $question->attempt !== $approval->attempt => $this->say($question, 'replaced'),
            default => $this->say($question, 'closed'),
        };
    }

    /** @param array<string, string> $with */
    private function say(Question $question, string $key, array $with = []): string
    {
        return $this->strings->get("automation_pro:customer.{$key}", $with, $question->locale);
    }
}
