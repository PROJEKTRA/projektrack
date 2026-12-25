<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Authorization\Permissions;
use App\Models\User;
use App\SavedViews\ListSource;
use Illuminate\Validation\Rule;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectField;
use Modules\Projects\Domain\ProjectFields;
use Modules\Projects\Domain\Projects;

/** The portfolio under a name (S-1809). */
final class PortfolioViews extends ListSource
{
    public function __construct(private readonly Projects $projects, private readonly ProjectFields $fields, private readonly Permissions $permissions) {}

    public function list(): string
    {
        return 'portfolio';
    }

    public function module(): string
    {
        return 'projects';
    }

    public function scope(): string
    {
        return 'projects:read';
    }

    public function may(User $user, string $of): bool
    {
        return $of === '' && in_array('projects.view', $this->permissions->anywhere($user), true);
    }

    public function fit(array $given, User $user, string $of): array
    {
        $visible = $this->fields->visible($user, null);
        $columns = array_map(fn (ProjectField $f): string => "field.{$f->id}", array_filter($visible, fn (ProjectField $f): bool => $f->in_list));
        $kept = self::keeping($given, [
            'status' => [Rule::in(Project::STATUSES)], 'group' => [Rule::in(PortfolioView::GROUPS)],
            'sort' => [Rule::in([...PortfolioView::SORTS, ...$columns])], 'dir' => [Rule::in(['asc', 'desc'])],
        ]);
        $field = is_array($given['field'] ?? null) ? self::keeping($given['field'], array_fill_keys(array_map(fn (ProjectField $f): string => $f->id, $visible), ['string', 'max:255'])) : [];

        return $field === [] ? $kept : [...$kept, 'field' => $field];
    }

    public function url(array $address, string $of): string
    {
        return route('projects.portfolio', $address, false);
    }

    public function count(array $address, User $user): int
    {
        $query = $this->projects->visibleTo($user);
        if (is_string($address['status'] ?? null)) {
            $query->where('status', $address['status']);
        }
        $this->fields->filter($query, $address['field'] ?? null, $user);

        return $query->reorder()->count();
    }
}
