<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\SecondLook;

use App\Audit\AuditLog;
use App\Authorization\Permissions;
use App\Authorization\UserType;
use App\Models\AuditEntry;
use App\Models\User;
use App\Settings\Settings;
use App\Settings\SettingsSaving;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Brick\Money\Currency;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * From an amount on, a document goes out only with the yes of a second person (S-1890, S-1891).
 * Off until a company sets the amount. The modules ask here before they send or number a document, so
 * the page, the API, rules and everything else meet the same question.
 *
 * @phpstan-type State array{id: string, action: string, status: string, asked_by: string|null, asked_at: string, decided_by: string|null, decided_at: string|null, reason: string|null, amount_minor: int, currency: string, details: array<string, mixed>, used: bool, current: bool, can_decide: bool}
 */
final class SecondLooks
{
    /** For the API description: what a document says about its second look. */
    public const array SCHEMA = ['type' => 'object', 'required' => ['needed', 'answers'], 'description' => 'The approval of a second person, from the amount in the settings on.', 'properties' => [
        'needed' => ['type' => 'boolean', 'description' => 'It goes out only with a current approval.'],
        'answers' => ['type' => 'array', 'description' => 'Newest first.', 'items' => ['type' => 'object', 'required' => ['id', 'action', 'status', 'current', 'can_decide'], 'properties' => [
            'id' => ['type' => 'string'], 'action' => ['type' => 'string', 'enum' => ['send', 'finalize', 'cancel', 'credit']], 'status' => ['type' => 'string', 'enum' => ['open', 'approved', 'refused', 'replaced']],
            'asked_by' => ['type' => ['string', 'null']], 'asked_at' => ['type' => 'string', 'format' => 'date-time'], 'decided_by' => ['type' => ['string', 'null']], 'decided_at' => ['type' => ['string', 'null'], 'format' => 'date-time'], 'reason' => ['type' => ['string', 'null']],
            'amount_minor' => ['type' => 'integer'], 'currency' => ['type' => 'string'], 'details' => ['type' => 'object'], 'used' => ['type' => 'boolean'],
            'current' => ['type' => 'boolean', 'description' => 'Nothing was changed since it was asked for, and it was not used yet.'], 'can_decide' => ['type' => 'boolean'],
        ]]],
    ]];

    /** For the API description: the answer of the second person. */
    public const array ANSWER = ['type' => 'object', 'required' => ['approved'], 'properties' => ['approved' => ['type' => 'boolean'], 'reason' => ['type' => ['string', 'null'], 'maxLength' => 500, 'description' => 'Required for a no.']]];

    /** What the audit log says of a question. */
    private const array LOGGED = ['asked', 'given', 'refused', 'used'];

    /** Set while somebody asks: then nothing goes out, whatever the answer is. */
    private bool $asking = false;

    public function __construct(private readonly AuditLog $audit, private readonly TenantContext $tenant, private readonly Permissions $permissions) {}

    public function on(string $module): bool
    {
        return $this->limit($module) !== null;
    }

    /**
     * Refuses the act unless it is below the amount or somebody else said yes to exactly this.
     *
     * @param  Closure(string, string): (BigRational|null)  $rate  from one currency to another today; null when there is none
     * @return array{look?: string} the question that was answered with yes, for the entry of the act in the audit log
     *
     * @throws SecondLookNeeded
     */
    public function ensure(Subject $subject, Closure $rate): array
    {
        $needs = $this->needs($subject->module, $subject->amountMinor, $subject->currency, $rate);
        if ($this->asking) {
            throw $needs ? new SecondLookNeeded($subject) : ValidationException::withMessages(['second_look' => __('core:second_look.not_needed')]);
        }
        if (! $needs) {
            $this->forget($subject->record);

            return [];
        }
        $yes = $this->of($subject->record)->where('action', $subject->action)->where('mark', $subject->mark)->lockForUpdate()->orderByDesc('id')->first();
        if ($yes === null || $yes->status !== 'approved' || $yes->used_at !== null) {
            throw new SecondLookNeeded($subject);
        }
        // Rolled back with the act when it fails after all.
        $yes->update(['used_at' => now()]);
        $this->log($subject->module, 'used', $yes, $subject->record, $subject->name, $rate);

        return ['look' => $yes->id];
    }

    /** A draft was thrown away: nobody has to answer for it any more. */
    public function forget(Model $record): void
    {
        $this->of($record)->where('status', 'open')->update(['status' => 'replaced']);
    }

    /** @param Closure(string, string): (BigRational|null) $rate */
    public function needs(string $module, int $amountMinor, string $currency, Closure $rate): bool
    {
        $limit = $this->limit($module);
        if ($limit === null) {
            return false;
        }
        $base = $this->tenant->current()->base_currency;
        $one = $currency === $base ? BigRational::one() : $rate($currency, $base);
        // Not to be compared, so somebody looks at it.
        if ($one === null) {
            return true;
        }

        // Rounded as a document prints it, or 999.9963 would show 1,000.00 and pass.
        return BigRational::of(BigDecimal::ofUnscaledValue(abs($amountMinor), Currency::of($currency)->getDefaultFractionDigits()))->multipliedBy($one)
            ->toScale(Currency::of($base)->getDefaultFractionDigits(), RoundingMode::HalfUp)->isGreaterThanOrEqualTo($limit);
    }

    /**
     * Asks for the yes. The act itself runs up to the point where it would need it, so that everything
     * else that is wrong is said first; nothing of it stays.
     *
     * @param  Closure(): mixed  $act
     * @param  User|null  $actor  null for a repeated invoice, which nobody asks about
     * @param  Closure(string, string): (BigRational|null)  $rate
     */
    public function ask(string $module, Closure $act, ?User $actor, Closure $rate): SecondLook
    {
        $subject = $this->subject($module, $act);

        return DB::transaction(function () use ($subject, $actor, $rate): SecondLook {
            // Two who ask at once get one question.
            $subject->record->newQuery()->whereKey($subject->record->getKey())->lockForUpdate()->first();
            $last = $this->of($subject->record)->where('action', $subject->action)->orderByDesc('id')->first();
            if ($last !== null && $last->mark === $subject->mark && $last->used_at === null && in_array($last->status, ['open', 'approved'], true)) {
                throw ValidationException::withMessages(['second_look' => __("core:second_look.already.{$last->status}")]);
            }
            $people = $this->deciders($subject->module)->reject(fn (User $u): bool => in_array($u->id, [...$subject->authors, ...($actor === null ? [] : [$actor->id])], true));
            if ($people->isEmpty()) {
                throw ValidationException::withMessages(['second_look' => __('core:second_look.nobody')]);
            }
            $this->of($subject->record)->where('action', $subject->action)->where('status', 'open')->update(['status' => 'replaced']);
            $look = SecondLook::query()->create([
                'record_type' => $subject->record->getTable(), 'record_id' => $subject->record->getKey(), 'action' => $subject->action, 'version' => $subject->version, 'mark' => $subject->mark,
                'amount_minor' => $subject->amountMinor, 'currency' => $subject->currency, 'details' => $subject->details === [] ? null : $subject->details, 'status' => 'open', 'asked_by' => $actor?->id,
            ]);
            $this->log($subject->module, 'asked', $look, $subject->record, $subject->name, $rate, $actor);
            $notice = new SecondLookNotice($subject->module, 'asked', $subject->name, $actor->name ?? '', $subject->url);
            DB::afterCommit(fn () => $people->each(fn (User $u) => rescue(fn () => $u->notify($notice))));

            return $look;
        }, 3);
    }

    /**
     * The answer of a second person.
     *
     * @param  array{name: string, url: string, authors: list<string>, rate: Closure(string, string): (BigRational|null)}  $about
     * @param  Closure(SecondLook): mixed  $act  what was asked about, as it would be done now
     */
    public function decide(string $module, Model $record, string $id, bool $yes, ?string $reason, User $user, array $about, Closure $act): SecondLook
    {
        abort_unless($this->permissions->allows($user, "{$module}.approve"), 403);
        $reason = trim((string) $reason);
        if (! $yes && $reason === '') {
            throw ValidationException::withMessages(['reason' => __('core:second_look.reason')]);
        }

        return DB::transaction(function () use ($module, $record, $id, $yes, $reason, $user, $about, $act): SecondLook {
            // Held first, as the act does: no change comes in between.
            $record->newQuery()->whereKey($record->getKey())->lockForUpdate()->first();
            $look = $this->of($record)->lockForUpdate()->findOrFail($id);
            if ($look->status !== 'open') {
                throw ValidationException::withMessages(['second_look' => __('core:second_look.decided')]);
            }
            if ($look->asked_by === $user->id || in_array($user->id, $about['authors'], true)) {
                throw ValidationException::withMessages(['second_look' => __('core:second_look.own')]);
            }
            if ($yes) {
                // A yes is for what was asked about, and only while it could be done.
                $subject = $this->subject($module, fn (): mixed => $act($look));
                if ($subject->action !== $look->action || ! hash_equals($look->mark, $subject->mark)) {
                    throw ValidationException::withMessages(['second_look' => __('core:second_look.changed')]);
                }
            }
            $look->update(['status' => $yes ? 'approved' : 'refused', 'decided_by' => $user->id, 'decided_at' => now(), 'reason' => $reason === '' ? null : $reason]);
            $this->log($module, $yes ? 'given' : 'refused', $look, $record, $about['name'], $about['rate'], $user);
            $asked = $look->asked_by === null ? null : User::query()->whereNull('deactivated_at')->find($look->asked_by);
            if ($asked !== null) {
                $notice = new SecondLookNotice($module, $yes ? 'approved' : 'refused', $about['name'], $user->name, $about['url']);
                DB::afterCommit(fn () => rescue(fn () => $asked->notify($notice)));
            }

            return $look;
        }, 3);
    }

    /**
     * The questions about a document and their answers, the newest first.
     *
     * @param  list<string>  $authors
     * @param  array<string, string>  $marks  what a document looks like now, by action; an answer about anything else is not current
     * @return list<State>
     */
    public function history(string $module, Model $record, User $user, array $authors, array $marks = []): array
    {
        $looks = $this->of($record)->orderByDesc('id')->limit(20)->get();
        if ($looks->isEmpty()) {
            return [];
        }
        $names = User::query()->whereIn('id', [...$looks->pluck('asked_by')->filter(), ...$looks->pluck('decided_by')->filter()])->pluck('name', 'id');
        $name = fn (?string $id): ?string => $id === null ? null : (is_string($names[$id] ?? null) ? $names[$id] : null);
        $may = $this->on($module) && $this->permissions->allows($user, "{$module}.approve") && ! in_array($user->id, $authors, true);
        $seen = [];

        return array_values($looks->map(function (SecondLook $l) use ($name, $may, $user, $marks, &$seen): array {
            $newest = ! isset($seen[$l->action]);
            $seen[$l->action] = true;
            $current = $newest && $l->used_at === null && (! isset($marks[$l->action]) || hash_equals($marks[$l->action], $l->mark));

            return [
                'id' => $l->id, 'action' => $l->action, 'status' => $l->status, 'asked_by' => $name($l->asked_by), 'asked_at' => $l->created_at->toIso8601String(), 'decided_by' => $name($l->decided_by), 'decided_at' => $l->decided_at?->toIso8601String(),
                'reason' => $l->reason, 'amount_minor' => $l->amount_minor, 'currency' => $l->currency, 'details' => $l->details ?? [], 'used' => $l->used_at !== null, 'current' => $current,
                'can_decide' => $may && $l->status === 'open' && $l->asked_by !== $user->id,
            ];
        })->all());
    }

    /**
     * Who made a document and everybody who changed it, as the audit log has it: every change is written there.
     *
     * @param  list<string>  $besides  entries that change nothing of what goes out
     * @return list<string>
     */
    public function authors(string $module, Model $record, array $besides): array
    {
        return Lists::strings(AuditEntry::query()->where('subject_type', $record->getTable())->where('subject_id', $record->getKey())->whereNotNull('actor_id')
            ->whereNotIn('action', [...$besides, ...array_map(fn (string $what): string => "{$module}.second_look_{$what}", self::LOGGED)])->distinct()->pluck('actor_id'));
    }

    /**
     * What waits for the yes of a person, for their first page: it leads to what waits longest.
     *
     * @return list<array{label: string, value: string, href: string}>
     */
    public function card(string $module, string $table, User $user): array
    {
        if (! $this->on($module) || ! $this->permissions->allows($user, "{$module}.approve")) {
            return [];
        }
        $waiting = SecondLook::query()->where('record_type', $table)->where('status', 'open')->where(fn (Builder $q) => $q->whereNull('asked_by')->orWhere('asked_by', '!=', $user->id))->orderBy('id');
        $first = $waiting->first();

        return $first === null ? [] : [['label' => "core:second_look.dashboard.{$module}", 'value' => (string) $waiting->count(), 'href' => "/{$module}/{$first->record_id}"]];
    }

    /** The rule of two people needs two who may say yes: otherwise nobody could look at what one of them wrote. */
    public function check(SettingsSaving $saving): void
    {
        $value = $saving->values['approval_from'] ?? null;
        if ($value !== null && $value !== app(Settings::class)->get("{$saving->component}.approval_from") && $this->deciders($saving->component)->count() < 2) {
            throw ValidationException::withMessages(['approval_from' => __('core:second_look.alone')]);
        }
    }

    /** What the act is refused for; nothing of the act stays. */
    private function subject(string $module, Closure $act): Subject
    {
        $none = fn (): ValidationException => ValidationException::withMessages(['second_look' => __('core:second_look.not_needed')]);
        if (! $this->on($module)) {
            throw $none();
        }
        $this->asking = true;
        try {
            DB::transaction(function () use ($act, $none): never {
                $act();
                // It never came to the question: nothing would go out with it.
                throw $none();
            });
        } catch (SecondLookNeeded $e) {
            return $e->subject;
        } finally {
            $this->asking = false;
        }
    }

    /**
     * What an auditor needs to follow a yes: which question, about what exactly, and against which amount and rate it
     * was measured then. Never the reason: the log cannot forget it, the question can.
     *
     * @param  value-of<self::LOGGED>  $what
     * @param  Closure(string, string): (BigRational|null)  $rate
     */
    private function log(string $module, string $what, SecondLook $look, Model $record, string $name, Closure $rate, ?User $actor = null): void
    {
        $base = $this->tenant->current()->base_currency;
        $one = $look->currency === $base ? BigRational::one() : $rate($look->currency, $base);
        $this->audit->record("{$module}.second_look_{$what}", $record, [
            'number' => $name, 'action' => $look->action, 'amount_minor' => $look->amount_minor, 'currency' => $look->currency, 'look' => $look->id, 'version' => $look->version, 'mark' => $look->mark,
            'limit' => $this->limit($module)?->__toString(), 'rate' => $one === null ? null : (string) $one->toScale(10, RoundingMode::HalfUp)->strippedOfTrailingZeros(),
        ], $actor);
    }

    private function limit(string $module): ?BigDecimal
    {
        $value = app(Settings::class)->get("{$module}.approval_from");

        return is_string($value) && $value !== '' ? BigDecimal::of(str_replace(',', '.', $value)) : null;
    }

    /** @return Builder<SecondLook> */
    private function of(Model $record): Builder
    {
        return SecondLook::query()->where('record_type', $record->getTable())->where('record_id', $record->getKey());
    }

    /** @return Collection<int, User> */
    private function deciders(string $module): Collection
    {
        return User::query()->whereNull('deactivated_at')->whereNotIn('user_type', [UserType::Portal, UserType::Service])->orderBy('id')->get()->toBase()
            ->filter(fn (User $u): bool => $this->permissions->allows($u, "{$module}.approve"))->values();
    }
}
