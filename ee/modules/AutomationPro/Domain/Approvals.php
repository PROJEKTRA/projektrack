<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use App\Audit\AuditLog;
use App\Authorization\Permissions;
use App\Authorization\StandIn;
use App\Authorization\StandIns;
use App\Automation\Automations;
use App\Automation\Happened;
use App\Automation\Woken;
use App\I18n\Strings;
use App\I18n\TenantLanguages;
use App\Models\User;
use App\SharedLinks\SharedLinks;
use App\Support\Lists;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Approvals rules ask for (ADR-0007 point 12), in up to five steps one after the other (S-1909). In a step one yes is
 * enough, or all have to agree; a single no refuses. Not answered in time counts as no. Only the people of the step
 * that waits are asked: everybody else hears of it when it is their turn. While somebody is away, their deputy may
 * answer for them (S-2001); that is asked for at each answer, so it ends with the absence.
 *
 * @phpstan-import-type Step from Approval
 *
 * @phpstan-type More array{steps: list<Step>, item: array{0: string, 1: string}|null, started_by: string|null, written_by: string|null, seal: string}
 */
final class Approvals
{
    private const int MAX_PEOPLE = 20;

    public const int MAX_STEPS = 5;

    /** Times an approval begins, so that changes do not ask people and customers for ever. */
    public const int MAX_ATTEMPTS = 10;

    /** Characters an approval shows; what goes out after it has to fit in. */
    public const int MAX_SHOWN = 15000;

    public function __construct(private readonly AuditLog $audit, private readonly TenantLanguages $languages, private readonly Automations $automations, private readonly Clock $clock, private readonly StandIns $standIns, private readonly SharedLinks $links, private readonly Strings $strings, private readonly Permissions $permissions, private readonly Questions $questions) {}

    /**
     * @param  list<string>  $people  of the first step
     * @param  More|null  $more  null for a question in one step that nothing else belongs to
     */
    public function ask(string $subject, ?string $link, array $people, bool $everybody, CarbonImmutable $due, User $as, ?string $detail = null, ?string $projectId = null, bool $byAi = false, ?string $about = null, ?array $more = null): Approval
    {
        $steps = $more['steps'] ?? [['name' => '', 'ask' => 'team', 'who' => $people, 'everybody' => $everybody, 'days' => 0, 'to' => [], 'text' => '']];
        // A step nobody can answer is said at once, not after the others have worked.
        foreach ($steps as $step) {
            if ($step['ask'] === 'team' && $this->active($step['who'])->isEmpty()) {
                throw ValidationException::withMessages(['who' => __('automation:run.nobody')]);
            }
        }
        [$approval, $tell] = DB::transaction(function () use ($subject, $link, $everybody, $due, $as, $detail, $projectId, $byAi, $about, $more, $steps): array {
            $approval = Approval::query()->create([
                'subject' => mb_substr($subject, 0, 255), 'detail' => $detail === '' ? null : $detail, 'link' => $link, 'asked_by' => $as->id, 'project_id' => $projectId, 'about' => $about, 'by_ai' => $byAi, 'everybody' => $everybody, 'status' => 'open', 'due_at' => $due,
                'attempt' => 1, 'position' => 1, 'plan' => $steps, 'sends_hash' => $more['seal'] ?? null, 'item_type' => $more['item'][0] ?? null, 'item_id' => $more['item'][1] ?? null, 'started_by' => $more['started_by'] ?? null, 'written_by' => $more['written_by'] ?? null,
            ]);

            return [$approval, $this->begin($approval, 1, $due)];
        });
        self::tell($tell);

        return $approval;
    }

    /** @param string $seen what the reader was shown, from Approval::seen() */
    public function decide(string $id, bool $approved, ?string $comment, User $user, string $seen): void
    {
        [$approval, $tell, $anew] = DB::transaction(function () use ($id, $approved, $comment, $user, $seen): array {
            $approval = Approval::query()->lockForUpdate()->find($id);
            [$vote, $for] = $approval === null ? [null, null] : $this->turnOf($approval, $user);
            // Whoever was not asked learns nothing about it.
            abort_if($approval === null || $vote === null, 404);
            if (! $approval->waits() || $vote->approved !== null || $vote->attempt !== $approval->attempt || $vote->position !== $approval->position) {
                throw ValidationException::withMessages(['approval' => __('automation_pro:errors.decided')]);
            }
            if (! hash_equals($approval->seen(), $seen)) {
                throw ValidationException::withMessages(['approval' => __('automation_pro:errors.anew')]);
            }
            if (! $approved && trim((string) $comment) === '') {
                throw ValidationException::withMessages(['comment' => __('automation_pro:errors.reason')]);
            }
            $again = $this->again($approval);
            if ($again !== null) {
                return [$approval, $again, true];
            }
            $vote->update(['approved' => $approved, 'comment' => $comment, 'decided_at' => now(), 'shown_hash' => $approval->shown(), 'decided_by' => $for === null ? null : $user->id]);
            $tell = $approved ? ($approval->everybody && $this->pending($approval) ? [] : $this->goOn($approval)) : $this->end($approval, 'refused');
            $this->audit->record($approved ? 'automation_pro.approved' : 'automation_pro.refused', $approval, ['subject' => $approval->subject, 'status' => $approval->status, 'step' => $vote->position, ...($for === null ? [] : ['stands_in_for' => $for->id])], $user);

            return [$approval, $tell, false];
        }, 3);
        self::tell($tell);
        $this->over($approval, $user->id);
        if ($anew) {
            throw ValidationException::withMessages(['approval' => __('automation_pro:errors.anew')]);
        }
    }

    /**
     * A contact of the customer answers (S-2000), once and only what they were shown.
     *
     * @param  string  $seen  hash of what the page showed
     * @param  array{name: string, via: 'link'|'portal', shared_link_id: string|null, ip_prefix: string|null, browser: string}  $how
     */
    public function answer(string $questionId, bool $approved, ?string $comment, string $seen, array $how): void
    {
        $this->audit->shortenAddress();
        // Before the transaction: its first read has to be the lock, or it would not see an answer given a moment ago.
        $approvalId = Question::query()->findOrFail($questionId)->approval_id;
        [$approval, $tell, $anew] = DB::transaction(function () use ($approvalId, $questionId, $approved, $comment, $seen, $how): array {
            // The approval first, as for every answer: two at the same moment count once.
            $approval = Approval::query()->lockForUpdate()->findOrFail($approvalId);
            $question = Question::query()->lockForUpdate()->findOrFail($questionId);
            $say = fn (string $key): string => $this->strings->get("automation_pro:customer.{$key}", [], $question->locale);
            if (! $this->questions->open($question, $approval) || ! $this->questions->stands($question)) {
                throw ValidationException::withMessages(['question' => $say('closed')]);
            }
            if (! hash_equals($question->shown_hash, $seen)) {
                throw ValidationException::withMessages(['question' => $say('replaced')]);
            }
            if (! $approved && trim((string) $comment) === '') {
                throw ValidationException::withMessages(['comment' => $say('reason')]);
            }
            $again = $this->again($approval);
            if ($again !== null) {
                return [$approval, $again, $say('replaced')];
            }
            $question->update([...$how, 'approved' => $approved, 'comment' => $comment, 'decided_at' => now()]);
            $tell = $approved ? ($approval->everybody && $this->pending($approval) ? [] : $this->goOn($approval)) : $this->end($approval, 'refused');
            $this->audit->record($approved ? 'automation_pro.customer_approved' : 'automation_pro.customer_refused', $approval, ['subject' => $approval->subject, 'step' => $question->position, 'hash' => $question->shown_hash, 'via' => $how['via'], 'link' => $how['shared_link_id']]);

            return [$approval, $tell, null];
        }, 3);
        self::tell($tell);
        $this->over($approval, null);
        if ($anew !== null) {
            throw ValidationException::withMessages(['question' => $anew]);
        }
    }

    /** Contacts of a customer were changed: who is gone or has another address is not waited for. */
    public function contactsChanged(string $companyId): void
    {
        $open = Question::query()->where('company_id', $companyId)->whereNull('approved')->whereNull('ended_at')->orderBy('id')->get();
        $this->withdraw(array_values($open->reject(fn (Question $q): bool => $this->questions->stands($q))->all()));
    }

    /** @param list<Question> $questions nobody can answer any more */
    public function withdraw(array $questions): void
    {
        foreach ($questions as $question) {
            [$approval, $tell, $waited] = DB::transaction(function () use ($question): array {
                $approval = Approval::query()->lockForUpdate()->findOrFail($question->approval_id);
                $fresh = Question::query()->lockForUpdate()->findOrFail($question->id);
                if ($fresh->approved !== null || $fresh->ended_at !== null) {
                    return [$approval, [], false];
                }
                $mine = $this->questions->open($fresh, $approval);
                $this->questions->end($fresh);

                return [$approval, $mine && ! $this->pending($approval) ? $this->settle($approval, 'contact') : [], $mine];
            }, 3);
            self::tell($tell);
            $waited && $this->over($approval, null);
        }
    }

    /**
     * Where the run that asked stands: an approval whose time is over is closed as a no; one with another step to come
     * stays open, and the run goes on waiting.
     */
    public function close(string $id): Approval
    {
        [$approval, $late] = DB::transaction(function () use ($id): array {
            $approval = Approval::query()->lockForUpdate()->findOrFail($id);
            $late = $approval->status === 'open' && ! $approval->waits();
            $late && $this->end($approval, 'expired');

            return [$approval, $late];
        }, 3);
        if ($late) {
            $this->raise($approval, null);
        }

        return $approval;
    }

    /** The item of open approvals was changed: what people agreed to may no longer be what is sent. */
    public function changed(string $type, string $itemId): void
    {
        foreach (Lists::strings(Approval::query()->where('item_type', $type)->where('item_id', $itemId)->where('status', 'open')->pluck('id')) as $id) {
            [$approval, $tell, $waited] = DB::transaction(function () use ($id): array {
                $approval = Approval::query()->lockForUpdate()->findOrFail($id);
                $waited = $approval->waits();

                return [$approval, $waited ? $this->again($approval) ?? [] : [], $waited];
            }, 3);
            self::tell($tell);
            $waited && $this->over($approval, null);
        }
    }

    /** Somebody has no account any more: a step does not wait for them, and stops when nobody else is left. */
    public function left(User $person): void
    {
        foreach (Lists::strings(Vote::query()->where('user_id', $person->id)->whereNull('approved')->distinct()->pluck('approval_id')) as $id) {
            [$approval, $tell, $waited] = DB::transaction(function () use ($id): array {
                $approval = Approval::query()->lockForUpdate()->findOrFail($id);
                $tell = [];
                $waited = $approval->waits();
                if ($waited && ! $approval->asksCustomer() && ! $this->pending($approval)) {
                    $tell = $this->settle($approval, 'nobody');
                }

                return [$approval, $tell, $waited];
            }, 3);
            self::tell($tell);
            $waited && $this->over($approval, null);
        }
    }

    /** @return Builder<Approval> asked of a person: what waits for them, or what they answered and what is over */
    public function of(User $user, bool $open): Builder
    {
        $turn = fn (Builder $v, array $people): Builder => $v->whereIn('user_id', $people)->whereNull('approved')
            ->whereColumn('automation_approval_votes.attempt', 'automation_approvals.attempt')->whereColumn('automation_approval_votes.position', 'automation_approvals.position');
        $waiting = fn (Builder $q): Builder => $q->where('status', 'open')->where('due_at', '>', now())->whereHas('votes', fn (Builder $v) => $turn($v, [$user->id]));
        $away = $this->away($user);
        if ($open && $away !== []) {
            $others = Approval::query()->where('status', 'open')->where('due_at', '>', now())->whereHas('votes', fn (Builder $v) => $turn($v, array_map(fn (StandIn $s): string => $s->person->id, $away)))->with('votes')->get()
                ->filter(fn (Approval $a): bool => $this->turnOf($a, $user, $away)[1] !== null)->modelKeys();

            return Approval::query()->with('votes')->where(fn (Builder $q) => $q->where($waiting)->orWhereIn('id', $others))->orderByDesc('id');
        }

        return Approval::query()->with('votes')->whereHas('votes', fn (Builder $q) => $q->where('user_id', $user->id)->orWhere('decided_by', $user->id))->when($open, $waiting)->when(! $open, fn (Builder $q) => $q->whereNot($waiting))->orderByDesc('id');
    }

    /** @return Builder<Approval> those a rule of the person asks for, or that the person set off */
    public function askedBy(User $user): Builder
    {
        return Approval::query()->with('votes')->where(fn (Builder $q) => $q->where('asked_by', $user->id)->orWhere('started_by', $user->id))->orderByDesc('id');
    }

    /** One approval, for who was asked and for who asks; for everybody else it is not there. */
    public function find(string $id, User $user): Approval
    {
        $approval = Approval::query()->with('votes')->find($id);
        abort_if($approval === null || ! $this->knows($approval, $user), 404);

        return $approval;
    }

    /**
     * What the person can answer now, by themselves or for somebody who is away.
     *
     * @param  list<StandIn>|null  $away  from away(), when several are asked for
     * @return array{seen: string|null, for: string|null}
     */
    public function answers(Approval $approval, User $user, ?array $away = null): array
    {
        [$vote, $for] = $this->turnOf($approval, $user, $away);
        $can = $approval->waits() && $vote !== null && $vote->approved === null && $vote->attempt === $approval->attempt && $vote->position === $approval->position;

        return ['seen' => $can ? $approval->seen() : null, 'for' => $can ? $for?->name : null];
    }

    /** @return list<StandIn> whom the person may answer for today; nobody while they look as somebody else */
    public function away(User $user): array
    {
        return $this->permissions->looksAs($user) ? [] : $this->standIns->of($user);
    }

    /** @return list<string> names of people who are away and asked, whom the person could answer for with a second factor */
    public function needSecondFactor(User $user): array
    {
        $behind = $this->permissions->looksAs($user) ? [] : $this->standIns->behindSecondFactor($user);
        $asked = $behind === [] ? collect() : Vote::query()->whereIn('user_id', array_map(fn (StandIn $s): string => $s->person->id, $behind))->whereNull('approved')
            ->whereHas('approval', fn (Builder $q) => $q->where('status', 'open')->where('due_at', '>', now())->whereColumn('automation_approvals.attempt', 'automation_approval_votes.attempt')->whereColumn('automation_approvals.position', 'automation_approval_votes.position'))->pluck('user_id');

        return array_values(array_map(fn (StandIn $s): string => $s->person->name, array_filter($behind, fn (StandIn $s): bool => $asked->contains($s->person->id))));
    }

    /** @return array{url: string|null}|null whether an item waits for an approval; where, only for who is part of it */
    public function waiting(string $type, string $itemId, User $user): ?array
    {
        $open = Approval::query()->where('item_type', $type)->where('item_id', $itemId)->where('status', 'open')->where('due_at', '>', now())->orderBy('id')->get();
        $own = $open->first(fn (Approval $a): bool => $this->knows($a, $user));

        return $open->isEmpty() ? null : ['url' => $own === null ? null : route('automation_pro.approvals.show', $own->id, false)];
    }

    /**
     * The text people are shown: what goes out after a yes, and what AI wrote.
     *
     * @param  array<array-key, mixed>  $sends
     */
    public static function detail(array $sends, string $answer): string
    {
        $detail = implode("\n\n", array_filter($sends, fn (mixed $t): bool => is_string($t) && $t !== ''));

        return $answer === '' ? $detail : trim(__('automation_pro:ai.written')."\n\n{$answer}\n\n{$detail}");
    }

    /**
     * Whether the person reads what goes out after a yes. Who only set the rule off reads the outcome and the reasons:
     * the texts were written with the rights of the owner of the rule.
     *
     * @param  list<StandIn>|null  $away
     */
    public function reads(Approval $approval, User $user, ?array $away = null): bool
    {
        return $approval->asked_by === $user->id || $this->turnOf($approval, $user, $away)[0] !== null;
    }

    private function knows(Approval $approval, User $user): bool
    {
        return in_array($user->id, [$approval->asked_by, $approval->started_by], true) || $this->turnOf($approval, $user)[0] !== null;
    }

    /**
     * What the person is asked now; else what somebody is asked whom they stand in for; else what they answered or
     * were asked before. A deputy never answers for their own request or their own rule, and nobody has two voices: who
     * is named in any step of the approval answers for themselves only.
     *
     * @param  list<StandIn>|null  $away
     * @return array{Vote|null, User|null} the vote, and for whom it is
     */
    private function turnOf(Approval $approval, User $user, ?array $away = null): array
    {
        $votes = $approval->votes()->orderBy('id')->get();
        $turn = $votes->where('attempt', $approval->attempt)->where('position', $approval->position);
        $own = $turn->firstWhere('user_id', $user->id);
        if ($own !== null) {
            return [$own, null];
        }
        $before = $votes->last(fn (Vote $v): bool => $v->user_id === $user->id || $v->decided_by === $user->id);
        $spoke = $votes->contains(fn (Vote $v): bool => $v->attempt === $approval->attempt && $v->approved !== null && ($v->user_id === $user->id || $v->decided_by === $user->id));
        if (! $spoke && ! $this->owns($approval, $user) && ! in_array($user->id, self::named($approval), true)) {
            $others = [];
            foreach ($away ?? $this->away($user) as $standIn) {
                $vote = $turn->firstWhere('user_id', $standIn->person->id);
                $vote === null || $others[] = [$vote, $standIn->person];
            }
            $found = array_find($others, fn (array $o): bool => $o[0]->approved === null) ?? $others[0] ?? null;
            if ($found !== null) {
                return $found;
            }
        }

        return [$before, null];
    }

    /** @return list<string> everybody a step asks, also one to come, and who spoke in an approval before this one (A4) */
    private static function named(Approval $approval): array
    {
        return array_merge(...array_column($approval->plan ?? [], 'who'), ...array_column($approval->plan ?? [], 'out'));
    }

    /** Whether the approval is about what the person asked for, or a rule of theirs. */
    private function owns(Approval $approval, User $user): bool
    {
        return in_array($user->id, [$approval->asked_by, $approval->started_by, $approval->written_by], true);
    }

    /**
     * Tells the owner of the rule when a step can only wait: who is asked is away, and the deputy is the one who
     * asked, wrote the rule or is asked as well (S-2001).
     *
     * @param  Collection<int, User>  $users
     * @return list<Closure(): mixed>
     */
    private function stuck(Approval $approval, Collection $users): array
    {
        $barred = User::query()->whereIn('id', array_filter([$approval->asked_by, $approval->started_by, $approval->written_by, ...$users->modelKeys(), ...self::named($approval)]))->whereNull('deactivated_at')->orderBy('id')->get();
        $away = [];
        foreach ($barred as $deputy) {
            foreach ([...$this->standIns->of($deputy), ...$this->standIns->behindSecondFactor($deputy)] as $standIn) {
                if ($users->contains('id', $standIn->person->id)) {
                    $away[$standIn->person->id] = $standIn->person->name;
                }
            }
        }
        $owner = $away === [] || (! $approval->everybody && count($away) < $users->count()) ? null : User::query()->whereNull('deactivated_at')->find($approval->written_by ?? $approval->asked_by);

        return $owner === null ? [] : [fn () => $owner->notify(new ApprovalNotice($approval->subject, $approval->id, 'away', implode(', ', $away)))];
    }

    /**
     * Asks the people of a step.
     *
     * @param  list<string>  $told  people who hear in another way that it is their turn
     * @return list<Closure(): mixed> what is told once this is saved
     */
    private function begin(Approval $approval, int $position, ?CarbonImmutable $due = null, array $told = []): array
    {
        $step = ($approval->plan ?? [])[$position - 1] ?? throw new \LogicException("No step {$position}.");
        $due ??= $this->clock->after($step['days'] > 0 ? $step['days'] : 14, 'days');
        if ($step['ask'] === 'customer') {
            // The link has to live as long as the question.
            $due = $due->min(CarbonImmutable::now()->addDays($this->links->maxDays()));
        }
        $approval->update(['position' => $position, 'everybody' => $step['everybody'], 'due_at' => $due]);
        $this->automations->paused()?->postpone("approval:{$approval->id}", $due);
        if ($step['ask'] === 'customer') {
            $asked = $this->questions->ask($approval, $step);
            foreach ($asked as $question) {
                SendQuestion::dispatch($approval->tenant_id, $question->id);
            }

            return $asked === [] ? $this->end($approval, 'stopped', 'contact') : [];
        }
        $users = $this->active($step['who']);
        if ($users->isEmpty()) {
            return $this->end($approval, 'stopped', 'nobody');
        }
        foreach ($users as $user) {
            Vote::query()->create(['approval_id' => $approval->id, 'user_id' => $user->id, 'attempt' => $approval->attempt, 'position' => $position]);
        }

        return [...$this->stuck($approval, $users), ...array_values($users->reject(fn (User $u): bool => in_array($u->id, $told, true))->map(fn (User $u): Closure => fn () => $u->notify(new ApprovalNotice($approval->subject, $approval->id)))->all())];
    }

    /** @return list<Closure(): mixed> */
    private function goOn(Approval $approval): array
    {
        return $approval->position < count($approval->plan ?? []) ? $this->begin($approval, $approval->position + 1) : $this->end($approval, 'approved');
    }

    /**
     * @param  'approved'|'refused'|'expired'|'stopped'  $status
     * @return list<Closure(): mixed>
     */
    private function end(Approval $approval, string $status, ?string $why = null): array
    {
        $approval->update(['status' => $status, 'why' => $why]);

        return [];
    }

    /**
     * Begins with the first step when what would be sent is no longer what people were shown (S-1909). A question in
     * one step keeps what it showed, and that is what goes out.
     *
     * @return list<Closure(): mixed>|null null while nothing has changed
     */
    private function again(Approval $approval): ?array
    {
        $plan = $approval->plan ?? [];
        $now = (count($plan) < 2 && ! $approval->asksCustomer()) || $approval->sends_hash === null ? null : $this->automations->paused()?->renew("approval:{$approval->id}", $approval->sends_hash);
        if ($now === null) {
            return null;
        }
        if ($approval->attempt >= self::MAX_ATTEMPTS) {
            return $this->end($approval, 'stopped', 'often');
        }
        $people = Lists::strings($approval->votes()->where('attempt', $approval->attempt)->pluck('user_id')->unique());
        $approval->fill(['attempt' => $approval->attempt + 1, 'detail' => self::detail([...$now['sends'], ...self::forCustomer($now['leaves'])], $now['answer']), 'sends_hash' => $now['seal']]);
        $texts = $now['leaves'];
        $approval->plan = array_map(function (array $s) use (&$texts): array {
            return $s['ask'] === 'customer' ? [...$s, 'text' => array_shift($texts) ?? $s['text']] : $s;
        }, $plan);
        $this->audit->record('automation_pro.approval_anew', $approval, ['subject' => $approval->subject, 'attempt' => $approval->attempt]);
        $told = array_values($this->active($people)->map(fn (User $u): Closure => fn () => $u->notify(new ApprovalNotice($approval->subject, $approval->id, 'anew')))->all());
        if (mb_strlen((string) $approval->detail) > self::MAX_SHOWN) {
            $approval->detail = null;

            return [...$told, ...$this->end($approval, 'stopped', 'long')];
        }

        if ($now['unread'] && ($plan[0]['ask'] ?? '') === 'customer') {
            return [...$told, ...$this->end($approval, 'stopped', 'ai')];
        }
        if (Questions::bringsAddress($plan, $now['raw'], $now['leaves'])) {
            return [...$told, ...$this->end($approval, 'stopped', 'address')];
        }

        return [...$told, ...$this->begin($approval, 1, null, $people)];
    }

    /** Whether the step still waits for an answer; nobody waits for who has no account or is no contact any more. */
    private function pending(Approval $approval): bool
    {
        return $approval->asksCustomer() ? $this->questions->waiting($approval)->exists()
            : $approval->turn()->whereNull('approved')->whereIn('user_id', User::query()->whereNull('deactivated_at')->select('id'))->exists();
    }

    /**
     * Nobody is left to answer: with a yes the step is done, without one nobody can say it.
     *
     * @return list<Closure(): mixed>
     */
    private function settle(Approval $approval, string $why): array
    {
        $yes = $approval->asksCustomer() ? Question::query()->where('approval_id', $approval->id)->where('attempt', $approval->attempt)->where('position', $approval->position)->where('approved', true)->exists()
            : $approval->turn()->where('approved', true)->exists();

        return $yes ? $this->goOn($approval) : $this->end($approval, 'stopped', $why);
    }

    /**
     * Questions to customers as people of the company read them.
     *
     * @param  list<string>  $texts
     * @return list<string>
     */
    public static function forCustomer(array $texts): array
    {
        return array_map(fn (string $text): string => __('automation_pro:approvals.to_customer', ['text' => $text]), $texts);
    }

    /**
     * @param  array<array-key, mixed>  $people
     * @return Collection<int, User> who can answer at all
     */
    private function active(array $people): Collection
    {
        return User::query()->whereIn('id', $people)->whereNull('deactivated_at')->whereNotIn('user_type', ['portal', 'service'])->orderBy('id')->limit(self::MAX_PEOPLE)->get();
    }

    /** The run goes on when there is an outcome, and other rules hear of it. */
    private function over(Approval $approval, ?string $actorId): void
    {
        if ($approval->status !== 'open') {
            event(new Woken("approval:{$approval->id}"));
            $approval->status === 'stopped' || $this->raise($approval, $actorId);
        }
    }

    /** For other rules (S-1889). What people wrote with their answer is no word: only who was asked reads it. */
    private function raise(Approval $approval, ?string $actorId): void
    {
        [$trigger, $item] = [...explode(' ', $approval->about ?? '', 2), ''];
        event(new Happened('automation_pro.approval', null, $approval->project_id, $actorId, ['outcome' => $approval->status], [
            'approval.subject' => $approval->subject, 'approval.outcome' => (string) __("automation_pro:status.{$approval->status}", [], $this->languages->official()),
            // Nobody said yes to these words of AI, so they do not leave the company with another rule.
            ...($approval->by_ai && $approval->status !== 'approved' ? ['ai.unread' => 'approval.subject'] : []),
            // The subject tells of what the other rule started on.
        ], about: ['trigger' => $trigger, 'item' => $item === '' ? null : $item, 'words' => ['approval.subject']]));
    }

    /** @param list<Closure(): mixed> $tell */
    private static function tell(array $tell): void
    {
        foreach ($tell as $say) {
            $say();
        }
    }
}
