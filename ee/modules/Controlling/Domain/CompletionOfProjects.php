<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Domain;

use App\Models\ApiToken;
use App\Models\User;
use App\Modules\TenantModules;
use Modules\Projects\Contracts\CompletionCost;
use Modules\Projects\Domain\Figures;
use Modules\Projects\Domain\Progress;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\WorkPackage;

/** The cost at completion of the earned value (S-1918) for the light of projects (S-1921), counted in the same place. */
final readonly class CompletionOfProjects implements CompletionCost
{
    public function __construct(private Figures $figures, private TenantModules $modules) {}

    public function available(): bool
    {
        return $this->modules->isEnabled('controlling');
    }

    public function seenBy(User $user, ?Project $project): bool
    {
        return $user->can('controlling.view', $project === null ? [] : [$project]) && (! $user->currentAccessToken() instanceof ApiToken || $user->tokenCan('controlling:read'));
    }

    public function of(array $projectIds): array
    {
        $packages = [];
        foreach (WorkPackage::query()->whereIn('project_id', $projectIds)->orderBy('path')->get() as $package) {
            $packages[$package->project_id][] = $package;
        }
        $result = [];
        foreach ($this->figures->standing(array_values(Project::query()->whereIn('id', $projectIds)->get()->all())) as $id => $figures) {
            $of = $packages[$id] ?? [];
            $spent = EarnedValue::spent($of, Progress::of($of), $figures);
            // Nothing planned, or nothing spent: there is nothing to say yet.
            if ($spent['planned'] > 0 && $spent['actual'] !== 0) {
                $result[$id] = ['planned_minor' => $spent['planned'], 'at_completion_minor' => $spent['end']];
            }
        }

        return $result;
    }
}
