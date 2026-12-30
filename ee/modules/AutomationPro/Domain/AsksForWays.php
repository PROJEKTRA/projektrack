<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use App\Audit\AuditLog;
use App\Automation\Automations;
use App\Automation\Happened;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Modules\Work\Contracts\Tasks;
use Modules\Work\Contracts\WayApprovals;

/**
 * The approval a way of a workflow needs (S-1915). A rule on the trigger "way" says who approves, in as many steps as an
 * approval can have; after the last yes the task moves in the name of who said it.
 */
final readonly class AsksForWays implements WayApprovals
{
    /** The trigger. Only who designs workflows sets up a rule on it: it says who opens a way of the whole company. */
    public const string WAY = 'automation_pro.way';

    /** Seconds in which a second click asks nobody again; after that the open approval is there. */
    private const int TWICE = 60;

    public function __construct(private TenantModules $modules, private Automations $automations, private AuditLog $audit, private Tasks $tasks, private TenantContext $tenant) {}

    public function offered(): bool
    {
        return $this->modules->isEnabled('automation_pro') && $this->modules->isEnabled('automation');
    }

    public function ask(array $way, User $by): void
    {
        if (! $this->offered()) {
            $this->refuse('work:errors.approval_off');
        }
        $happened = new Happened(self::WAY, $way['task'], $way['project'], $by->id, facts: [
            'way' => self::value($way['workflow'], $way['key']), 'task' => $way['task'], 'workflow' => $way['workflow'], 'key' => $way['key'], 'from' => $way['from'], 'to' => $way['to'],
        ], values: ['way.name' => $way['name']]);
        if (Approval::query()->where('about', self::WAY." {$way['task']}")->where('status', 'open')->where('due_at', '>', now())->exists()) {
            $this->refuse('automation_pro:errors.way_waits');
        }
        $rules = $this->automations->paused()?->listening($happened) ?? 0;
        if ($rules !== 1) {
            // Two rules would ask two groups, and the faster one would decide.
            $this->refuse($rules === 0 ? 'automation_pro:errors.way_nobody' : 'automation_pro:errors.way_several');
        }
        if (! Cache::add("automation_pro.way:{$this->tenant->id()}:{$way['task']}", '1', self::TWICE)) {
            $this->refuse('automation_pro:errors.way_waits');
        }
        $this->audit->record('automation_pro.way_asked', ['issues', $way['task']], ['way' => $way['name'], 'from' => $way['from'], 'to' => $way['to']], $by);
        event($happened);
    }

    /** Whether the run is about a way and stands on the task it was asked for. */
    public static function isFor(Happened $happened): bool
    {
        return $happened->trigger === self::WAY && $happened->itemId === ($happened->facts['task'] ?? null);
    }

    /** @return list<string> who said something in an approval of this run already: nobody counts twice (A4) */
    public static function spoken(Happened $happened): array
    {
        return array_values(array_filter(explode(' ', $happened->trigger === self::WAY ? $happened->values['way.spoken'] ?? '' : '')));
    }

    /**
     * What an approval leaves for those after it: who spoke, and what a no does. A refusal closes the way for the whole
     * run; when nobody answered, only an approval that comes in its place can still open it.
     *
     * @return array<string, string>
     */
    public static function leaves(Approval $approval, Happened $happened): array
    {
        if ($happened->trigger !== self::WAY) {
            return [];
        }
        $spoke = $approval->votes->whereNotNull('approved')->map(fn (Vote $v): string => $v->decided_by ?? $v->user_id)->all();

        return ['way.spoken' => implode(' ', array_unique([...self::spoken($happened), ...$spoke])), ...match ($approval->status) {
            'refused' => ['way.refused' => '1'],
            'expired' => ['way.expired' => $approval->id],
            default => [],
        }];
    }

    /**
     * Marks the approvals that are asked for when nobody answered this one.
     *
     * @param  array<array-key, mixed>  $steps
     * @return array<array-key, mixed>
     */
    public static function inPlaceOf(string $approval, array $steps): array
    {
        foreach ($steps as $i => $step) {
            if (is_array($step)) {
                $steps[$i] = self::inPlaceOf($approval, $step);
                if (($step['do'] ?? null) === 'automation_pro.approve' && is_array($steps[$i]['settings'] ?? null)) {
                    $steps[$i]['settings']['in_place_of'] = $approval;
                }
            }
        }

        return $steps;
    }

    /**
     * The task takes the way it was asked for, in the name of who said yes last.
     *
     * @param  string  $inPlaceOf  the approval nobody answered, where this one was asked for instead
     */
    public function approved(Approval $approval, Happened $happened, User $as, string $inPlaceOf): void
    {
        if (($happened->values['way.refused'] ?? '') !== '' || ($happened->values['way.expired'] ?? '') !== $inPlaceOf) {
            throw ValidationException::withMessages(['who' => __('automation_pro:errors.way_refused')]);
        }
        $fact = fn (string $key): string => is_string($happened->facts[$key] ?? null) ? $happened->facts[$key] : '';
        $yes = $approval->votes->filter(fn (Vote $v): bool => $v->attempt === $approval->attempt && $v->approved === true)->sortBy(['decided_at', 'id'])->values();
        $people = $yes->map(fn (Vote $v): string => $v->decided_by ?? $v->user_id);
        $customer = Question::query()->where('approval_id', $approval->id)->where('attempt', $approval->attempt)->where('approved', true)->exists();
        if (! $customer && $people->reject(fn (string $id): bool => $id === $happened->actorId)->isEmpty()) {
            // A step that names only the owner of the rule is a confirmation; for a way it takes somebody else.
            throw ValidationException::withMessages(['who' => __('automation_pro:errors.way_own')]);
        }
        $this->tasks->approved($fact('task'), $fact('workflow'), $fact('key'), $fact('from'), $fact('to'), User::query()->find($people->last()) ?? $as);
    }

    public static function value(string $workflow, string $way): string
    {
        return "{$workflow}:{$way}";
    }

    private function refuse(string $why): never
    {
        throw ValidationException::withMessages(['transition' => __($why)]);
    }
}
