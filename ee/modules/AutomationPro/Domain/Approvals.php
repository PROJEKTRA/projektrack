<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use App\Audit\AuditLog;
use App\Automation\Woken;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Approvals rules ask for (ADR-0007 point 12): one yes is enough, or all have
 * to agree; a single no refuses. Not answered in time counts as no.
 */
final class Approvals
{
    private const int MAX_PEOPLE = 20;

    public function __construct(private readonly AuditLog $audit) {}

    /** @param list<string> $people */
    public function ask(string $subject, ?string $link, array $people, bool $everybody, CarbonImmutable $due, User $as, ?string $detail = null): Approval
    {
        $users = User::query()->whereIn('id', $people)->whereNull('deactivated_at')->where('user_type', '!=', 'portal')->orderBy('id')->limit(self::MAX_PEOPLE)->get();
        if ($users->isEmpty()) {
            throw ValidationException::withMessages(['who' => __('automation:run.nobody')]);
        }
        $approval = DB::transaction(function () use ($subject, $link, $users, $everybody, $due, $as, $detail): Approval {
            $approval = Approval::query()->create(['subject' => mb_substr($subject, 0, 255), 'detail' => $detail === '' ? null : $detail, 'link' => $link, 'asked_by' => $as->id, 'everybody' => $everybody, 'status' => 'open', 'due_at' => $due]);
            foreach ($users as $user) {
                Vote::query()->create(['approval_id' => $approval->id, 'user_id' => $user->id]);
            }

            return $approval;
        });
        $users->each(fn (User $u) => $u->notify(new ApprovalNotice($approval->subject)));

        return $approval;
    }

    public function decide(string $id, bool $approved, ?string $comment, User $user): void
    {
        $approval = DB::transaction(function () use ($id, $approved, $comment, $user): Approval {
            $approval = Approval::query()->lockForUpdate()->find($id);
            $vote = $approval?->votes()->where('user_id', $user->id)->first();
            // Whoever was not asked learns nothing about it.
            abort_if($approval === null || $vote === null, 404);
            if ($approval->status !== 'open' || $approval->due_at->isPast() || $vote->approved !== null) {
                throw ValidationException::withMessages(['approval' => __('automation_pro:errors.decided')]);
            }
            if (! $approved && trim((string) $comment) === '') {
                throw ValidationException::withMessages(['comment' => __('automation_pro:errors.reason')]);
            }
            $vote->update(['approved' => $approved, 'comment' => $comment, 'decided_at' => now()]);
            if (! $approved || ! $approval->everybody || $approval->votes()->whereNull('approved')->doesntExist()) {
                $approval->update(['status' => $approved ? 'approved' : 'refused']);
            }
            $this->audit->record($approved ? 'automation_pro.approved' : 'automation_pro.refused', $approval, ['subject' => $approval->subject, 'status' => $approval->status], $user);

            return $approval;
        }, 3);
        if ($approval->status !== 'open') {
            event(new Woken("approval:{$approval->id}"));
        }
    }

    /** The outcome for the rule that asked; whoever did not answer in time said no. */
    public function close(string $id): Approval
    {
        Approval::query()->whereKey($id)->where('status', 'open')->update(['status' => 'expired']);

        return Approval::query()->findOrFail($id);
    }

    /** @return Builder<Approval> asked of a person */
    public function of(User $user, bool $open): Builder
    {
        $waiting = fn (Builder $q): Builder => $q->where('status', 'open')->where('due_at', '>', now());

        return Approval::query()->with('votes')
            ->whereIn('id', Vote::query()->where('user_id', $user->id)->when($open, fn (Builder $q) => $q->whereNull('approved'))->select('approval_id'))
            ->when($open, $waiting)
            ->when(! $open, fn (Builder $q) => $q->where(fn (Builder $o) => $o->whereNot($waiting)->orWhereIn('id', Vote::query()->where('user_id', $user->id)->whereNotNull('approved')->select('approval_id'))))
            ->orderByDesc('id');
    }
}
