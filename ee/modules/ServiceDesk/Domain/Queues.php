<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Audit\AuditLog;
use App\Authorization\Permissions;
use App\Models\User;
use App\Support\Lists;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The queues requests are worked through in (S-1897): ready ones, and those the company adds. Each holds what its
 * filter finds among the requests the person sees, and its number counts the same.
 *
 * @phpstan-type Queue array{key: string, name: string, filter: array<string, string>, sort: string, own: bool, handed_only: bool, head_id: string|null, people: list<string>}
 */
final readonly class Queues
{
    /** Every page counts all of them. */
    public const int MOST = 30;

    /** In the order of what is due first; without targets the oldest comes first. */
    private const array READY = [
        'unplaced' => [['placed' => 'no', 'status' => RequestFilter::OPEN], 'oldest'],
        'new' => [['assignee' => 'none', 'status' => 'received,in_work'], 'due'],
        'mine' => [['assignee' => 'me', 'status' => RequestFilter::OPEN], 'due'],
        'waiting' => [['status' => 'waiting'], 'oldest'],
        'open' => [['status' => RequestFilter::OPEN], 'due'],
        'solved' => [['status' => 'solved'], 'newest'],
    ];

    /** How far a queue is walked through from one request to the next. */
    private const int WALK = 2000;

    public function __construct(private RequestReader $reader, private RequestFilter $filter, private QueueContents $contents, private Permissions $permissions, private AuditLog $audit) {}

    /** @return list<Queue> those the person can open */
    public function all(User $user): array
    {
        $agent = $this->permissions->allows($user, RequestReader::AGENT);
        $queues = [];
        foreach (self::READY as $key => [$filter, $sort]) {
            if ($key !== 'unplaced' || $agent) {
                $queues[] = ['key' => $key, 'name' => __("servicedesk:queue.{$key}"), 'filter' => $filter, 'sort' => $sort, 'own' => false, 'handed_only' => false, 'head_id' => null, 'people' => []];
            }
        }
        foreach (ServiceQueue::query()->with('people')->orderBy('name')->get() as $queue) {
            $queues[] = ['key' => $queue->id, 'name' => $queue->name, 'filter' => $queue->filter, 'sort' => $queue->sort, 'own' => true, 'handed_only' => $queue->handed_only, 'head_id' => $queue->head_id, 'people' => Lists::strings($queue->people->pluck('user_id'))];
        }

        return $queues;
    }

    /** @return list<array{key: string, name: string, filter: array<string, string>, sort: string, own: bool, handed_only: bool, head_id: string|null, people: list<string>, count: int}> */
    public function counted(User $user): array
    {
        return array_map(fn (array $q): array => [...$q, 'count' => $this->contents->narrow($this->reader->seen($user), $q, $user)->count()], $this->all($user));
    }

    /**
     * What an address asks for: its filters across all queues (S-1979), else the queue it names, else what is new.
     *
     * @param  array<string, string>  $filters
     * @return Queue
     */
    public function asked(array $filters, ?string $key, User $user): array
    {
        return $filters === [] ? $this->find($key ?? 'new', $user)
            : ['key' => '', 'name' => __('servicedesk:find.found'), 'filter' => array_diff_key($filters, ['sort' => '']), 'sort' => $filters['sort'] ?? 'newest', 'own' => false, 'handed_only' => false, 'head_id' => null, 'people' => []];
    }

    /** @return Queue */
    public function find(string $key, User $user): array
    {
        abort_if($key === 'unplaced' && ! $this->permissions->allows($user, RequestReader::AGENT), 403);

        return array_find($this->all($user), fn (array $q): bool => $q['key'] === $key) ?? abort(404);
    }

    /**
     * @param  Queue  $queue
     * @return Builder<ServiceRequest> in its order
     */
    public function requests(array $queue, User $user): Builder
    {
        return $this->filter->order($this->contents->narrow($this->reader->seen($user), $queue, $user), $queue['sort']);
    }

    /**
     * Where a request stands in a queue, and what is before and after it. One that has left the queue, because
     * somebody took it for example, keeps its place in the order, so that the way goes on from there.
     *
     * @param  Queue  $queue
     * @return array{key: string, name: string, previous: string|null, next: string|null, position: int|null, total: int}
     */
    public function around(array $queue, ServiceRequest $request, User $user): array
    {
        $inside = Lists::strings($this->requests($queue, $user)->limit(self::WALK)->pluck('id'));
        $ids = in_array($request->id, $inside, true) ? $inside
            : Lists::strings($this->filter->order(ServiceRequest::query()->whereIn('id', [...$inside, $request->id]), $queue['sort'])->pluck('id'));
        $at = (int) array_search($request->id, $ids, true);

        return [
            'key' => $queue['key'], 'name' => $queue['name'], 'previous' => $ids[$at - 1] ?? null, 'next' => $ids[$at + 1] ?? null,
            'position' => $ids === $inside ? $at + 1 : null, 'total' => count($inside),
        ];
    }

    /**
     * @param  array<string, string>  $filter
     * @param  string|null  $head  who is told by rules when something is wrong in it
     * @param  bool  $handedOnly  holds only what was handed to it
     * @param  list<string>  $people  among whom rules give its requests out, in this order
     *
     * @throws ValidationException
     */
    public function save(?ServiceQueue $queue, string $name, array $filter, string $sort, User $actor, ?string $head = null, bool $handedOnly = false, array $people = []): ServiceQueue
    {
        return DB::transaction(function () use ($queue, $name, $filter, $sort, $actor, $head, $handedOnly, $people): ServiceQueue {
            if (ServiceQueue::query()->where('name', $name)->when($queue !== null, fn (Builder $q) => $q->whereKeyNot($queue?->id))->exists()) {
                throw ValidationException::withMessages(['name' => __('servicedesk:errors.queue_name')]);
            }
            if ($queue === null && ServiceQueue::query()->count() >= self::MOST) {
                throw ValidationException::withMessages(['name' => __('servicedesk:errors.queues', ['count' => self::MOST])]);
            }
            $new = $queue === null;
            $queue ??= new ServiceQueue;
            $queue->fill(['name' => $name, 'filter' => $filter, 'sort' => $sort, 'head_id' => $head, 'handed_only' => $handedOnly])->save();
            // Who stays keeps the turn.
            QueuePerson::query()->where('service_queue_id', $queue->id)->whereNotIn('user_id', $people)->delete();
            foreach ($people as $position => $id) {
                QueuePerson::query()->updateOrCreate(['service_queue_id' => $queue->id, 'user_id' => $id], ['position' => $position]);
            }
            $this->audit->record($new ? 'servicedesk.queue_created' : 'servicedesk.queue_changed', $queue, ['name' => $name], $actor);

            return $queue;
        });
    }

    public function delete(ServiceQueue $queue, User $actor): void
    {
        DB::transaction(function () use ($queue, $actor): void {
            // What was handed to it stays where its filters put it.
            ServiceRequest::query()->where('service_queue_id', $queue->id)->update(['service_queue_id' => null]);
            $queue->delete();
            $this->audit->record('servicedesk.queue_deleted', $queue, ['name' => $queue->name], $actor);
        });
    }
}
