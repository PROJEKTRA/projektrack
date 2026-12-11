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
    /**
     * Statuses in order with their category; by template, an item may move between all of them unless "ways" says otherwise.
     *
     * @var array<string, array{statuses: non-empty-array<string, string>, ways?: list<array{0: string, 1: list<string>, 2: string, who?: string, require?: list<string>, assign?: string}>}>
     */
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
        'incident' => [
            'statuses' => ['new' => 'todo', 'doing' => 'in_progress', 'waiting' => 'in_progress', 'resolved' => 'in_progress', 'closed' => 'done'],
            'ways' => [
                ['start', ['new'], 'doing', 'assign' => 'actor'], ['wait', ['doing'], 'waiting', 'require' => ['comment']], ['go_on', ['waiting'], 'doing'],
                ['resolve', ['doing', 'waiting'], 'resolved', 'require' => ['assignee', 'comment']], ['close', ['resolved'], 'closed'], ['reopen', ['resolved', 'closed'], 'doing'],
            ],
        ],
        'request' => [
            'statuses' => ['new' => 'todo', 'approved' => 'todo', 'doing' => 'in_progress', 'waiting' => 'in_progress', 'done' => 'done', 'rejected' => 'done'],
            'ways' => [
                ['approve', ['new'], 'approved', 'who' => 'lead'], ['reject', ['new'], 'rejected', 'who' => 'lead', 'require' => ['comment']], ['start', ['approved'], 'doing', 'assign' => 'actor'],
                ['wait', ['doing'], 'waiting', 'require' => ['comment']], ['go_on', ['waiting'], 'doing'], ['finish', ['doing'], 'done', 'require' => ['assignee']], ['reopen', ['done', 'rejected'], 'new'],
            ],
        ],
        'problem' => [
            'statuses' => ['new' => 'todo', 'analysis' => 'in_progress', 'known' => 'in_progress', 'fixing' => 'in_progress', 'closed' => 'done'],
            'ways' => [
                ['analyze', ['new'], 'analysis', 'assign' => 'actor'], ['know', ['analysis'], 'known', 'require' => ['comment']], ['fix', ['known'], 'fixing', 'require' => ['assignee']],
                ['back', ['fixing'], 'analysis', 'require' => ['comment']], ['close', ['analysis', 'known', 'fixing'], 'closed', 'require' => ['comment', 'children_done']], ['reopen', ['closed'], 'analysis'],
            ],
        ],
        'change' => [
            'statuses' => ['draft' => 'todo', 'review' => 'todo', 'approved' => 'todo', 'doing' => 'in_progress', 'checking' => 'in_progress', 'done' => 'done', 'rejected' => 'done'],
            'ways' => [
                ['submit', ['draft'], 'review', 'require' => ['assignee', 'due_date']], ['approve', ['review'], 'approved', 'who' => 'lead'], ['reject', ['review'], 'rejected', 'who' => 'lead', 'require' => ['comment']],
                ['back', ['review', 'approved'], 'draft', 'require' => ['comment']], ['start', ['approved'], 'doing'], ['check', ['doing'], 'checking'], ['redo', ['checking'], 'doing', 'require' => ['comment']],
                ['finish', ['checking'], 'done', 'require' => ['children_done']], ['reopen', ['rejected'], 'draft'],
            ],
        ],
        'approval' => [
            'statuses' => ['draft' => 'todo', 'review' => 'in_progress', 'approved' => 'done', 'rejected' => 'done'],
            'ways' => [
                ['submit', ['draft'], 'review'], ['approve', ['review'], 'approved', 'who' => 'lead', 'assign' => 'reporter'], ['reject', ['review'], 'rejected', 'who' => 'lead', 'require' => ['comment'], 'assign' => 'reporter'],
                ['back', ['review'], 'draft', 'require' => ['comment'], 'assign' => 'reporter'], ['reopen', ['approved', 'rejected'], 'draft'],
            ],
        ],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::ALL);
    }

    /** @return array{statuses: non-empty-array<string, string>, ways?: list<array{0: string, 1: list<string>, 2: string, who?: string, require?: list<string>, assign?: string}>} */
    private static function template(string $key): array
    {
        return self::ALL[$key];
    }

    /** @return array{statuses: list<Status>, transitions: list<Transition>} */
    public static function content(string $key): array
    {
        $template = self::template($key);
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
