<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Authorization\UserType;
use App\Models\User;
use App\Support\Contains;
use App\Support\Lists;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Work\Contracts\Tasks;

/**
 * What a list of requests is narrowed down by, and its order: the same for queues and lists (S-1897). It narrows what
 * RequestReader::seen() gives and never opens more.
 *
 * company_id, request_type_id and project_id: an id. priority, status and channel: one or several with commas between.
 * assignee: me, none or an id. placed: "no" for what waits for a project.
 */
final readonly class RequestFilter
{
    public const string OPEN = 'received,in_work,waiting';

    public const array SORTS = ['oldest', 'newest', 'priority', 'due'];

    public function __construct(private Tasks $tasks, private CompanyDirectory $companies, private ProjectDirectory $projects, private Desk $desk) {}

    /** @return array<string, list<mixed>> rules for each part, by its name */
    public function rules(): array
    {
        $only = fn (Closure $is): Closure => function (string $attribute, mixed $value, Closure $fail) use ($is): void {
            is_string($value) && $is($value) || $fail(__('servicedesk:errors.filter'));
        };
        $some = fn (array $of): Closure => $only(function (string $value) use ($of): bool {
            $given = explode(',', $value);

            return array_all($given, fn (string $v): bool => in_array($v, $of, true)) && count($given) === count(array_unique($given));
        });
        $known = fn (Closure $is): Closure => $only(fn (string $value): bool => strlen($value) <= 26 && $is($value));

        return [
            'company_id' => [$known(fn (string $id): bool => $this->companies->names([$id]) !== [])],
            'request_type_id' => [$known(fn (string $id): bool => RequestType::query()->whereKey($id)->exists())],
            'project_id' => [$known(fn (string $id): bool => $this->projects->projects([$id]) !== [])],
            'priority' => [$some(Tasks::PRIORITIES)],
            'status' => [$some(ServiceRequest::STATUSES)],
            'channel' => [$some(ServiceRequest::CHANNELS)],
            'assignee' => [$known(fn (string $id): bool => in_array($id, ['me', 'none'], true) || User::query()->whereKey($id)->exists())],
        ];
    }

    /**
     * What an address of the list can hold (S-1979): q: number, customer, who asked, or a word; older: than this many days; sort.
     *
     * @return array<string, list<mixed>>
     */
    public function listRules(): array
    {
        return [...$this->rules(), 'q' => ['string', 'max:100'], 'older' => ['integer', 'between:1,366'], 'sort' => [Rule::in(self::SORTS)]];
    }

    /** The number somebody typed as R-1042, r1042 or 1042. */
    public static function number(string $term): ?int
    {
        return preg_match('/^(?:R-?)?(\d{1,9})\z/i', trim($term), $m) === 1 ? (int) $m[1] : null;
    }

    /**
     * Requests with a word both sides may read: the number, the subject and the messages.
     *
     * @param  Builder<ServiceRequest>  $query
     */
    public static function said(Builder $query, string $term): void
    {
        $query->where('number', self::number($term) ?? 0)
            ->orWhere(fn (Builder $q) => Contains::where($q, 'subject', $term))
            ->orWhereIn('id', ServiceMessage::query()->where(fn (Builder $q) => Contains::where($q, 'body', $term))->select('service_request_id'));
    }

    /**
     * @param  Builder<ServiceRequest>  $query
     * @param  array<string, string>  $by
     * @return Builder<ServiceRequest>
     */
    public function apply(Builder $query, array $by, ?User $user): Builder
    {
        foreach (['company_id', 'request_type_id', 'project_id'] as $part) {
            if (isset($by[$part])) {
                $query->where($part, $by[$part]);
            }
        }
        if (isset($by['q'])) {
            $term = trim($by['q']);
            $query->where(fn (Builder $any) => $any
                ->where(fn (Builder $q) => self::said($q, $term))
                ->orWhereIn('company_id', $this->companies->search($term))
                ->orWhere(fn (Builder $q) => Contains::where($q, 'requester_name', $term))
                ->orWhereIn('requester_id', User::query()->where('user_type', UserType::Portal)->where(fn (Builder $q) => Contains::where($q, 'name', $term))->select('id'))
                // Notes and the title of the task: only staff search here.
                ->orWhere(fn (Builder $task) => $task->where('task_gone', false)->whereIn('issue_id', $this->tasks->matching(['text' => $term]))));
        }
        if (isset($by['older'])) {
            $query->where('arrived_at', '<', now()->subDays((int) $by['older']));
        }
        if (isset($by['status'])) {
            $query->whereIn('public_status', explode(',', $by['status']));
        }
        if (isset($by['channel'])) {
            $query->whereIn('channel', explode(',', $by['channel']));
        }
        if (($by['placed'] ?? '') === 'no') {
            $query->where(self::unplaced(...));
        }
        if (isset($by['assignee'])) {
            // Without a task nobody can hold it.
            $query->where('task_gone', false)->whereIn('issue_id', $this->tasks->matching(['assignee' => $by['assignee'] === 'me' ? (string) $user?->id : $by['assignee']]));
        }
        if (isset($by['priority'])) {
            $priorities = explode(',', $by['priority']);
            $query->where(fn (Builder $q) => $q
                ->where(fn (Builder $placed) => $placed->where('task_gone', false)->whereIn('issue_id', $this->tasks->matching(['priorities' => $priorities])))
                // Until there is a task, the kind says how urgent it is.
                ->orWhere(fn (Builder $waits) => $waits->where(self::unplaced(...))->where(function (Builder $kind) use ($priorities): void {
                    $kind->whereIn('request_type_id', RequestType::query()->whereIn('priority', $priorities)->select('id'));
                    if (in_array('normal', $priorities, true)) {
                        $kind->orWhereNull('request_type_id');
                    }
                })));
        }

        return $query;
    }

    /**
     * @param  Builder<ServiceRequest>  $query
     * @return Builder<ServiceRequest>
     */
    public function order(Builder $query, string $sort): Builder
    {
        if ($sort === 'priority') {
            // What waits for a project comes first: nobody works on it until somebody places it.
            $query->orderByRaw('case when issue_id is null or task_gone = ? then 0 else 1 end', [true])->orderBy($this->tasks->rank('service_requests.issue_id'));
        }
        if ($sort === 'due') {
            // What runs out first; then what has no clock or stands still. Not every database puts "none" last.
            $query->orderBy(ServiceClock::query()->selectRaw("coalesce(min(due_at), '9999-12-31 00:00:00')")->whereColumn('service_clocks.service_request_id', 'service_requests.id')->whereIn('kind', ServiceClock::KINDS)->whereNull('ended_at'));
        }
        $way = $sort === 'newest' ? 'desc' : 'asc';

        return $query->orderBy('arrived_at', $way)->orderBy('number', $way);
    }

    /**
     * What the person can choose from in a filter: names of projects, people and, without the right to see customers, of
     * customers only from what they see.
     *
     * @param  Builder<ServiceRequest>  $requests  those the person sees
     * @return array{companies: list<array{id: string, name: string}>, kinds: list<array{id: string, name: string}>, projects: list<array{id: string, name: string}>, people: list<array{id: string, name: string}>, priorities: list<string>, channels: list<string>}
     */
    public function choices(User $user, Builder $requests): array
    {
        $seen = $this->tasks->projectIds($user);
        $known = $user->can('crm.view') ? null : Lists::strings($requests->distinct()->pluck('company_id'));
        $projects = array_values(array_filter($this->projects->active(), fn (array $p): bool => $seen === null || in_array($p['id'], $seen, true)));

        return [
            'companies' => array_values(array_map(fn (array $c): array => ['id' => $c['id'], 'name' => $c['name']], array_filter($this->companies->choices(), fn (array $c): bool => $known === null || in_array($c['id'], $known, true)))),
            'kinds' => array_values(RequestType::query()->orderBy('sort_order')->orderBy('id')->get()->map(fn (RequestType $t): array => ['id' => $t->id, 'name' => $this->desk->text($t->name)])->all()),
            'projects' => array_map(fn (array $p): array => ['id' => $p['id'], 'name' => "{$p['number']} {$p['name']}"], $projects),
            'people' => $this->people($user),
            'priorities' => Tasks::PRIORITIES, 'channels' => ServiceRequest::CHANNELS,
        ];
    }

    /** @return list<array{id: string, name: string}> the person and who else works in the projects they see */
    public function people(User $user): array
    {
        $seen = $this->tasks->projectIds($user);
        $projects = array_filter(array_column($this->projects->active(), 'id'), fn (string $id): bool => $seen === null || in_array($id, $seen, true));
        $members = array_merge(...array_values(array_map(fn (array $o): array => $o['members'], $this->projects->outline(array_values($projects)))));

        return array_values(User::query()->whereIn('id', array_values(array_unique([$user->id, ...$members])))->whereNull('deactivated_at')->whereNot('user_type', UserType::Portal)->orderBy('name')->get(['id', 'name'])->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name])->all());
    }

    /** @param Builder<ServiceRequest> $query */
    public static function unplaced(Builder $query): void
    {
        $query->whereNull('issue_id')->orWhere('task_gone', true);
    }
}
