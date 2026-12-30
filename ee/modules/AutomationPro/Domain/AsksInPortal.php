<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use App\I18n\Strings;
use App\Modules\TenantModules;
use App\SharedLinks\SharedLinks;
use Illuminate\Database\Eloquent\Builder;
use Modules\ServiceDesk\Contracts\PortalQuestions;

/** The same questions for contacts with an account of the portal (S-2000). */
final readonly class AsksInPortal implements PortalQuestions
{
    public function __construct(private Questions $questions, private Approvals $approvals, private TenantModules $modules, private Strings $strings) {}

    public function open(array $contacts, string $address): array
    {
        return array_values($this->of($contacts)->whereNull('approved')->whereNull('ended_at')->with('approval')->orderBy('id')->get()
            ->filter(fn (Question $q): bool => self::went($q, $address) && $this->questions->open($q, $q->approval))
            ->map(fn (Question $q): array => ['id' => $q->id, 'seen' => $q->shown_hash, 'seller' => $q->shown['seller'], 'text' => $q->shown['text'], 'until' => $q->shown['until'], 'note' => $q->shown['portal_note'], 'locale' => $q->locale, 'dir' => $this->strings->direction($q->locale)])->all());
    }

    public function answer(string $id, array $contacts, string $address, bool $approved, ?string $comment, string $seen, string $name, ?string $ip, ?string $userAgent): void
    {
        // What is for somebody else does not exist.
        $question = $this->of($contacts)->whereKey($id)->first();
        abort_unless($question !== null && self::went($question, $address), 404);
        $this->approvals->answer($id, $approved, $comment, $seen, ['name' => $name, 'via' => 'portal', 'shared_link_id' => null, 'ip_prefix' => SharedLinks::shortenIp($ip), 'browser' => SharedLinks::browserFamily($userAgent)]);
    }

    /** Compared here and not in SQL: a database can take é for e. */
    private static function went(Question $question, string $address): bool
    {
        return $question->recipient === mb_strtolower($address);
    }

    /**
     * @param  array<string, string>  $contacts
     * @return Builder<Question>
     */
    private function of(array $contacts): Builder
    {
        if ($contacts === [] || ! $this->modules->isEnabled('automation_pro')) {
            return Question::query()->whereKey([]);
        }

        return Question::query()->where(function (Builder $any) use ($contacts): void {
            foreach ($contacts as $company => $contact) {
                $any->orWhere(fn (Builder $one) => $one->where('company_id', $company)->where('contact_id', $contact));
            }
        });
    }
}
