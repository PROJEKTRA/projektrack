<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Authorization\Permissions;
use App\Authorization\ProjectMemberships;
use App\Models\User;
use Closure;
use Modules\Work\Contracts\Cover;
use Modules\Work\Contracts\Tasks;

/** Who can take a request today, and who stands in for whom where the company wants it (S-1914). */
final readonly class Covers
{
    public function __construct(private Cover $cover, private Desk $desk, private Tasks $tasks, private ProjectMemberships $memberships, private Permissions $permissions) {}

    /**
     * @param  list<string>|null  $ids  null for everybody
     * @return array<string, array{until: string, deputy: string|null}> who is away today; a deputy only where deputies take over requests
     */
    public function today(?array $ids = null): array
    {
        $away = $this->cover->today($ids);

        return $this->desk->settings()->deputies_take ? $away : array_map(fn (array $a): array => ['until' => $a['until'], 'deputy' => null], $away);
    }

    /** The deputy in place of a person who is away, when the deputy is here and may; else the person. No chains. */
    public function acting(User $person, Closure $may): User
    {
        $deputy = $this->today([$person->id])[$person->id]['deputy'] ?? null;
        $deputy = $deputy === null || $this->today([$deputy]) !== [] ? null : User::query()->find($deputy);

        return $deputy !== null && $may($deputy) ? $deputy : $person;
    }

    /**
     * @param  list<string>  $ids
     * @return list<User> in the same order, those who may work on a request of the project
     */
    public function able(array $ids, string $projectId): array
    {
        $ids = array_values(array_intersect($ids, $this->memberships->membersOf([$projectId])));
        $people = User::query()->whereIn('id', $ids)->whereNull('deactivated_at')->get()->keyBy('id');

        return array_values(array_filter(
            array_map(fn (string $id): ?User => $people->get($id), $ids),
            fn (?User $u): bool => $u !== null && $this->permissions->allows($u, RequestReader::AGENT) && $this->tasks->may($u, 'work.view', $projectId),
        ));
    }
}
