<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Http;

use App\Models\User;
use App\SavedViews\ListSource;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Work\Domain\Access;

/** The board of a project as somebody set it, under a name (S-1808). Which rows, colours and fields there are is known to the board. */
final class BoardViews extends ListSource
{
    public function __construct(private readonly Access $access, private readonly ProjectDirectory $projects) {}

    public function list(): string
    {
        return 'board';
    }

    public function module(): string
    {
        return 'work';
    }

    public function scope(): string
    {
        return 'work:read';
    }

    public function may(User $user, string $of): bool
    {
        return $this->access->may($user, 'work.view', $of) && $this->projects->projects([$of]) !== [];
    }

    public function fit(array $given, User $user, string $of): array
    {
        return self::keeping($given, [
            'lanes' => ['alpha', 'max:20'], 'colour' => ['alpha', 'max:20'], 'fields' => ['regex:/\A[a-z]+(,[a-z]+)*\z/', 'max:200'],
            'compact' => ['in:0,1'], 'wide' => ['in:0,1'],
            'text' => ['string', 'max:100'], 'assignee' => ['alpha_num', 'max:26'], 'priority' => ['alpha', 'max:20'],
        ]);
    }

    public function url(array $address, string $of): string
    {
        return route('work.board', ['project' => $of, ...$address], false);
    }

    public function count(array $address, User $user): ?int
    {
        return null;
    }
}
