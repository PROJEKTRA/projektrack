<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use Modules\Work\Contracts\Tasks;

/** Takes the task of a request to where the request is: closed by the customer, or open again (S-1996). */
final readonly class Steps
{
    public function __construct(private Desk $desk, private Tasks $tasks, private Robot $robot) {}

    /** Takes the task to a status that reads as solved, or away from it, where its workflow has such a way that asks for nothing. */
    public function take(ServiceRequest $request, bool $solved): void
    {
        if ($this->reads($request) !== ! $solved) {
            return;
        }
        $task = $this->tasks->facts([(string) $request->issue_id])[(string) $request->issue_id];
        $workflow = array_find($this->tasks->workflows(), fn (array $w): bool => $w['id'] === $task['workflow_id']);
        foreach ($workflow['statuses'] ?? [] as $status) {
            if (($this->desk->publicOf($task['workflow_id'], $status['key'], $status['category']) === 'solved') === $solved && $this->tasks->move($task['id'], $status['key'], $this->robot->account())) {
                return;
            }
        }
    }

    /** Whether its task reads as solved; null without a task. */
    public function reads(ServiceRequest $request): ?bool
    {
        $task = $request->unplaced() ? null : $this->tasks->facts([(string) $request->issue_id])[(string) $request->issue_id] ?? null;

        return $task === null ? null : $this->desk->publicOf($task['workflow_id'], $task['status'], $task['category']) === 'solved';
    }
}
