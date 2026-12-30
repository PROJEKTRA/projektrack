<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Audit\AuditLog;
use App\Authorization\Permissions;
use App\Authorization\ProjectMemberships;
use App\Models\User;
use App\Support\Lists;
use Illuminate\Support\Facades\DB;
use Modules\Work\Contracts\Availability;
use Modules\Work\Contracts\Tasks;

/**
 * Gives a request to somebody of a queue (S-1910): in turn, or to who has the fewest open requests. Only to who is
 * there, may see the request and is in its project; who is passed over keeps the place in the turn, and nobody reads why.
 *
 * @phpstan-type Given array{person: User|null, way: string|null, held: bool}
 */
final readonly class GivingOut
{
    public const array WAYS = ['turn', 'least'];

    public function __construct(private Tasks $tasks, private ProjectMemberships $memberships, private Availability $availability, private Permissions $permissions, private History $history, private Notices $notices, private AuditLog $audit) {}

    /**
     * @param  list<string>  $ways  one of WAYS each; the first that finds somebody counts
     * @param  string  $rule  by which rule
     * @param  bool  $trial  only says who it would be
     * @return Given held: somebody has it already
     */
    public function give(ServiceRequest $request, ServiceQueue $queue, array $ways, string $rule, User $actor, bool $trial): array
    {
        return DB::transaction(function () use ($request, $queue, $ways, $rule, $actor, $trial): array {
            // Two requests at the same moment: the second waits here and then sees whose turn it was.
            ServiceQueue::query()->lockForUpdate()->findOrFail($queue->id);
            $task = $this->tasks->facts([(string) $request->issue_id])[(string) $request->issue_id];
            if ($task['assignee_id'] !== null) {
                return ['person' => null, 'way' => null, 'held' => true];
            }
            $people = $this->there(Lists::strings(QueuePerson::query()->where('service_queue_id', $queue->id)->orderBy('turn')->orderBy('position')->pluck('user_id')), $task['project_id']);
            foreach ($ways as $way) {
                $person = $way === 'least' ? $this->leastBusy($people) : $people[0] ?? null;
                if ($person === null) {
                    continue;
                }
                if (! $trial) {
                    if ($this->tasks->take($task['id'], $person, $actor) !== null) {
                        return ['person' => null, 'way' => null, 'held' => true];
                    }
                    $last = QueuePerson::query()->where('service_queue_id', $queue->id)->max('turn');
                    QueuePerson::query()->where('service_queue_id', $queue->id)->where('user_id', $person->id)->update(['turn' => (is_numeric($last) ? (int) $last : 0) + 1]);
                    $this->history->add($request, 'given', null, ['who' => $person->id, 'way' => $way, 'rule' => $rule]);
                    $this->audit->record('servicedesk.request_given', $request, ['queue_id' => $queue->id, 'user_id' => $person->id, 'way' => $way], $actor);
                }

                return ['person' => $person, 'way' => $way, 'held' => false];
            }
            $trial || DB::afterCommit(fn () => $this->notices->nobodyFree($request, $queue));

            return ['person' => null, 'way' => null, 'held' => false];
        }, 3);
    }

    /**
     * @param  list<string>  $ids
     * @return list<User> in the same order, those who can take a request of the project today
     */
    private function there(array $ids, string $projectId): array
    {
        $ids = array_values(array_intersect($ids, $this->memberships->membersOf([$projectId])));
        $away = $this->availability->awayUntil($ids);
        $people = User::query()->whereIn('id', $ids)->whereNull('deactivated_at')->get()->keyBy('id');

        return array_values(array_filter(
            array_map(fn (string $id): ?User => isset($away[$id]) ? null : $people->get($id), $ids),
            fn (?User $u): bool => $u !== null && $this->permissions->allows($u, RequestReader::AGENT) && $this->tasks->may($u, 'work.view', $projectId),
        ));
    }

    /** @param list<User> $people of two who are equal the first, who was given one longer ago */
    private function leastBusy(array $people): ?User
    {
        $least = null;
        $fewest = PHP_INT_MAX;
        foreach ($people as $person) {
            $open = ServiceRequest::query()->where('public_status', '!=', 'solved')->where('task_gone', false)->whereIn('issue_id', $this->tasks->matching(['assignee' => $person->id]))->count();
            if ($open < $fewest) {
                [$least, $fewest] = [$person, $open];
            }
        }

        return $least;
    }
}
