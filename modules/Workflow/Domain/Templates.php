<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Workflow\Domain;

use Modules\Workflow\Contracts\Workflow;

/**
 * Shipped workflows (PRD-WF-03). Names are string keys, so they follow the
 * language of the reader until somebody writes their own.
 *
 * @phpstan-import-type Status from Workflow
 * @phpstan-import-type Transition from Workflow
 */
final class Templates
{
    /** Statuses in order with their category; by template, an item may move between all of them unless "ways" says otherwise. */
    private const array ALL = [
        'simple' => ['statuses' => ['todo' => 'todo', 'doing' => 'in_progress', 'done' => 'done']],
        'kanban' => ['statuses' => ['backlog' => 'todo', 'ready' => 'todo', 'doing' => 'in_progress', 'done' => 'done']],
        'scrum' => ['statuses' => ['todo' => 'todo', 'doing' => 'in_progress', 'review' => 'in_progress', 'done' => 'done']],
        'software' => [
            'statuses' => ['todo' => 'todo', 'doing' => 'in_progress', 'review' => 'in_progress', 'testing' => 'in_progress', 'done' => 'done'],
            'ways' => [
                ['start', ['todo'], 'doing', 'assign' => 'actor'], ['to_review', ['doing'], 'review', 'require' => ['assignee']], ['to_testing', ['review'], 'testing'], ['back', ['review', 'testing'], 'doing'],
                ['finish', ['testing'], 'done', 'require' => ['children_done']], ['stop', ['doing'], 'todo'], ['reopen', ['done'], 'todo'],
            ],
        ],
        'content' => [
            'statuses' => ['idea' => 'todo', 'writing' => 'in_progress', 'review' => 'in_progress', 'approved' => 'in_progress', 'published' => 'done'],
            'ways' => [
                ['start', ['idea'], 'writing', 'assign' => 'actor'], ['to_review', ['writing'], 'review', 'require' => ['assignee']], ['approve', ['review'], 'approved', 'who' => 'lead'], ['back', ['review', 'approved'], 'writing', 'require' => ['comment']],
                ['publish', ['approved'], 'published'], ['reopen', ['published'], 'writing'],
            ],
        ],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::ALL);
    }

    /** @return array{statuses: list<Status>, transitions: list<Transition>} */
    public static function content(string $key): array
    {
        $template = self::ALL[$key];
        $statuses = [];
        $transitions = [];
        foreach ($template['statuses'] as $status => $category) {
            $statuses[] = ['key' => $status, 'name' => "workflow:status.{$status}", 'category' => $category];
            if (! isset($template['ways'])) {
                $transitions[] = ['key' => "to_{$status}", 'name' => "workflow:status.{$status}", 'from' => [], 'to' => $status, 'who' => 'anyone', 'require' => [], 'assign' => 'keep'];
            }
        }
        foreach ($template['ways'] ?? [] as $way) {
            $transitions[] = ['key' => $way[0], 'name' => "workflow:transition.{$way[0]}", 'from' => $way[1], 'to' => $way[2], 'who' => $way['who'] ?? 'anyone', 'require' => $way['require'] ?? [], 'assign' => $way['assign'] ?? 'keep'];
        }

        return ['statuses' => $statuses, 'transitions' => $transitions];
    }
}
