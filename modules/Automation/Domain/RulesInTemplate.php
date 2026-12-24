<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Automation\Domain;

use App\Authorization\Permissions;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Contracts\TemplatePart;
use Modules\Projects\Contracts\TemplateTools;

/**
 * Rules of a project in a project template (PRD-PROJ-08). They arrive
 * switched off and are checked like those a person writes; one that names
 * something that does not exist here is left out.
 */
final class RulesInTemplate implements TemplatePart
{
    private const int MOST = 50;

    /** Stands for the project in a template. */
    private const string PROJECT = '{project}';

    public function __construct(private readonly Rules $rules, private readonly Permissions $permissions) {}

    public function apply(array $data, string $projectId, array $refs, TemplateTools $tools, User $actor): array
    {
        if ($this->permissions->allows($actor, 'automation.manage', $projectId)) {
            foreach (TemplateTools::rows($data['rules'] ?? null, self::MOST) as $row) {
                $name = $tools->text($row['name'] ?? null, 120);
                if ($name === null || ! is_array($row['content'] ?? null)) {
                    continue;
                }
                try {
                    $this->rules->save(null, $name, $projectId, self::swap(self::said($row['content'], $tools), self::PROJECT, $projectId), null, $actor);
                } catch (ValidationException) {
                    continue;
                }
            }
        }

        return [];
    }

    public function take(string $projectId, array &$refs, TemplateTools $tools, User $actor): array
    {
        $rules = [];
        foreach ($this->rules->visible($actor)->where('project_id', $projectId)->limit(self::MOST)->get() as $rule) {
            $rules[] = ['name' => $rule->name, 'content' => self::swap($this->rules->version($rule)->content, $projectId, self::PROJECT)];
        }

        return ['rules' => $rules];
    }

    /**
     * Texts that ship in several languages, in the one of the person.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private static function said(array $values, TemplateTools $tools): array
    {
        return array_map(fn (mixed $v): mixed => match (true) {
            is_array($v) && is_string($v['en'] ?? null) => $tools->text($v, 5000),
            is_array($v) => self::said($v, $tools),
            default => $v,
        }, $values);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private static function swap(array $values, string $from, string $to): array
    {
        return array_map(fn (mixed $v): mixed => is_array($v) ? self::swap($v, $from, $to) : ($v === $from ? $to : $v), $values);
    }
}
