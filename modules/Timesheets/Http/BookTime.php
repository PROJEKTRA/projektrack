<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Http;

use App\Assistant\Action;
use App\Assistant\Context;
use App\Assistant\Done;
use App\Assistant\Field;
use App\Assistant\Given;
use App\Assistant\Names;
use App\Assistant\Refused;
use App\Assistant\Step;
use App\Models\User;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Timesheets\Domain\Timesheets;

/** "Two hours on the website yesterday: talks with the customer" (S-1862). */
final class BookTime implements Action
{
    public function __construct(private readonly Timesheets $timesheets, private readonly ProjectDirectory $projects, private readonly TenantContext $tenant) {}

    public function key(): string
    {
        return 'book_time';
    }

    public function module(): string
    {
        return 'timesheets';
    }

    public function shape(): string
    {
        return '{"action":"book_time","project":name or number of the project,"package":name or code of the work package,"day":day of the work,"hours":number such as 1.5,"description":what was done}';
    }

    public function takes(): array
    {
        return ['project' => 'text', 'package' => 'text', 'day' => 'day', 'hours' => 'number', 'description' => 'text'];
    }

    public function scopes(): array
    {
        return ['timesheets:read', 'timesheets:write', 'projects:read'];
    }

    public function may(User $user): bool
    {
        return $user->can('timesheets.book');
    }

    public function propose(User $user, Given $given, Context $context): Step
    {
        $day = $given->text('day') ?? now($this->tenant->current()->timezone)->toDateString();
        $open = $this->projects->bookable($user->id, $day);
        $numbers = array_map(fn (array $p): string => $p['number'], $this->projects->projects(array_values(array_unique(array_column($open, 'project_id')))));
        $wanted = $given->text('project');
        $here = $wanted === null ? array_values(array_filter($open, fn (array $p): bool => $p['project_id'] === $context->page('project'))) : [];
        $found = $here !== [] ? $here : Names::matching($wanted, $open, fn (array $p): array => [$p['project'], $numbers[$p['project_id']] ?? '']);
        $found = Names::matching($given->text('package'), $found, fn (array $p): array => [$p['name'], $p['code']]);
        if ($open === []) {
            throw Refused::noMatch('timesheets:assistant.no_package');
        }
        // The others stay to choose from.
        $all = [...$found, ...array_filter($open, fn (array $p): bool => ! in_array($p, $found, true))];
        $package = Field::choice('work_package_id', 'timesheets:field.package', array_map(fn (array $p): array => ['value' => $p['id'], 'text' => "{$p['project']}: {$p['code']} {$p['name']}"], $all), value: count($found) === 1 ? $found[0]['id'] : null);
        if (count($found) !== 1 && ($wanted ?? $given->text('package')) !== null) {
            $package->open((string) __($found === [] ? 'timesheets:assistant.no_package' : 'core:assistant.several'));
        }
        $hours = $given->text('hours');

        return new Step([
            $package,
            Field::of('date', 'timesheets:field.date', $day, true, 'day'),
            Field::of('minutes', 'timesheets:field.hours', $hours === null ? null : (string) BigDecimal::of($hours)->multipliedBy(60)->toScale(0, RoundingMode::HalfUp), true, 'duration'),
            Field::of('description', 'timesheets:field.note', $given->text('description'), kind: 'long'),
        ], note: (string) __('timesheets:assistant.adds'));
    }

    public function run(User $user, array $values): Done
    {
        // Added to what the day already has: said twice is never written over.
        [$entry] = TimesheetController::changed(Request::create('/', 'PUT', [...array_intersect_key($values, ['work_package_id' => 0, 'date' => 0, 'minutes' => 0, 'description' => 0]), 'add' => true]), $this->timesheets, $user);
        if ($entry === null) {
            throw ValidationException::withMessages(['minutes' => __('timesheets:assistant.no_time')]);
        }
        $date = $entry->work_date->toDateString();

        return new Done($entry->id, (string) __('timesheets:assistant.booked', ['date' => $date]), route('timesheets.index', ['date' => $date], false));
    }
}
