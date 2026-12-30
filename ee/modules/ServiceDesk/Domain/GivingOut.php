<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Audit\AuditLog;
use App\Authorization\Permissions;
use App\Authorization\ProjectMemberships;
use App\I18n\Locales;
use App\Models\User;
use App\Support\Lists;
use Illuminate\Support\Facades\DB;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Work\Contracts\Availability;
use Modules\Work\Contracts\Tasks;

/**
 * Gives a request to somebody of a queue (S-1910): in turn, or to who has the fewest open requests. Only to who is
 * there, may see the request and is in its project; who is passed over keeps the place in the turn, and nobody reads why.
 *
 * It can also ask first for the person in charge of the customer, for the skills the kind of request needs, or for the
 * language of who asked (S-2002). What needs a skill goes to nobody without it once the order has asked for skills.
 *
 * @phpstan-type Given array{person: User|null, way: string|null, held: bool, missing: list<string>}
 */
final readonly class GivingOut
{
    public const array WAYS = ['turn', 'least', 'owner', 'skill', 'language'];

    public function __construct(private Tasks $tasks, private ProjectMemberships $memberships, private Availability $availability, private Permissions $permissions, private History $history, private Notices $notices, private AuditLog $audit, private CompanyDirectory $companies, private PortalAccounts $accounts, private Locales $locales) {}

    /**
     * @param  list<string>  $ways  one of WAYS each; the first that finds somebody counts
     * @param  string  $rule  by which rule
     * @param  bool  $trial  only says who it would be
     * @return Given held: somebody has it already; missing: the skills nobody there has
     */
    public function give(ServiceRequest $request, ServiceQueue $queue, array $ways, string $rule, User $actor, bool $trial): array
    {
        return DB::transaction(function () use ($request, $queue, $ways, $rule, $actor, $trial): array {
            // Two requests at the same moment: the second waits here and then sees whose turn it was.
            ServiceQueue::query()->lockForUpdate()->findOrFail($queue->id);
            $task = $this->tasks->facts([(string) $request->issue_id])[(string) $request->issue_id];
            if ($task['assignee_id'] !== null) {
                return ['person' => null, 'way' => null, 'held' => true, 'missing' => []];
            }
            $people = $this->there(Lists::strings(QueuePerson::query()->where('service_queue_id', $queue->id)->orderBy('turn')->orderBy('position')->pluck('user_id')), $task['project_id']);
            $needed = in_array('skill', $ways, true) ? RequestType::query()->find($request->request_type_id)->skills ?? [] : [];
            // From the moment the order asks for skills.
            $asked = $missing = [];
            foreach ($ways as $way) {
                if ($way === 'skill' && $needed !== []) {
                    $asked = $needed;
                    $people = array_values(array_filter($people, fn (User $u): bool => self::knows($u, $needed)));
                    $missing = $people === [] ? $needed : [];
                }
                $person = match ($way) {
                    'owner' => $this->owner($request, $task['project_id'], $asked),
                    'skill' => $needed === [] ? null : $this->leastBusy($people),
                    'language' => $this->leastBusy($this->speaking($people, (string) $this->accounts->recipient($request)[1])),
                    'least' => $this->leastBusy($people),
                    default => $people[0] ?? null,
                };
                if ($person === null) {
                    continue;
                }
                if (! $trial) {
                    if ($this->tasks->take($task['id'], $person, $actor) !== null) {
                        return ['person' => null, 'way' => null, 'held' => true, 'missing' => []];
                    }
                    $last = QueuePerson::query()->where('service_queue_id', $queue->id)->max('turn');
                    QueuePerson::query()->where('service_queue_id', $queue->id)->where('user_id', $person->id)->update(['turn' => (is_numeric($last) ? (int) $last : 0) + 1]);
                    $this->history->add($request, 'given', null, ['who' => $person->id, 'way' => $way, 'rule' => $rule]);
                    $this->audit->record('servicedesk.request_given', $request, ['queue_id' => $queue->id, 'user_id' => $person->id, 'way' => $way], $actor);
                }

                return ['person' => $person, 'way' => $way, 'held' => false, 'missing' => []];
            }
            $trial || DB::afterCommit(fn () => $this->notices->nobodyFree($request, $queue, $missing));

            return ['person' => null, 'way' => null, 'held' => false, 'missing' => $missing];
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

    /** Capitals and spaces do not matter: "Firewall " is "firewall". */
    public static function plain(string $word): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', '', $word));
    }

    /** @param list<string> $skills */
    private static function knows(User $user, array $skills): bool
    {
        return array_diff(array_map(self::plain(...), $skills), array_map(self::plain(...), $user->skills)) === [];
    }

    /**
     * The person in charge of the customer, in the queue or not, when there today.
     *
     * @param  list<string>  $skills
     */
    private function owner(ServiceRequest $request, string $projectId, array $skills): ?User
    {
        $owner = $this->companies->owner($request->company_id);

        return $owner === null || ! self::knows($owner, $skills) ? null : $this->there([$owner->id], $projectId)[0] ?? null;
    }

    /**
     * People write their languages as they like, in any language of the program: "German", "Deutsch C1", "njemački".
     *
     * @param  list<User>  $people
     * @return list<User>
     */
    private function speaking(array $people, string $locale): array
    {
        if ($locale === '') {
            return [];
        }
        $names = [mb_strtolower($locale)];
        foreach (array_unique([...$this->locales->available(), $locale, 'en']) as $in) {
            $names[] = mb_strtolower((string) locale_get_display_language($locale, $in));
        }

        return array_values(array_filter($people, fn (User $u): bool => array_any($u->languages, fn (string $word): bool => array_intersect(preg_split('/[^\p{L}\p{M}]+/u', mb_strtolower($word)) ?: [], $names) !== [])));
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
