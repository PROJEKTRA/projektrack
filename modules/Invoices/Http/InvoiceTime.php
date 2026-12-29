<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Http;

use App\Assistant\Action;
use App\Assistant\Context;
use App\Assistant\Done;
use App\Assistant\Field;
use App\Assistant\Given;
use App\Assistant\Names;
use App\Assistant\Step;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Modules\Invoices\Domain\Invoices;
use Modules\Projects\Contracts\ProjectDirectory;

/** "Invoice the hours of November for Portal" (S-1723). */
final class InvoiceTime implements Action
{
    public function __construct(private readonly Invoices $invoices, private readonly ProjectDirectory $projects, private readonly TenantContext $tenant) {}

    public function key(): string
    {
        return 'invoice_time';
    }

    public function module(): string
    {
        return 'invoices';
    }

    public function shape(): string
    {
        return '{"action":"invoice_time","project":name or number of the project,"from":first day,"to":last day} for hours that were booked and approved';
    }

    public function takes(): array
    {
        return ['project' => 'name', 'from' => 'day', 'to' => 'day'];
    }

    public function scopes(): array
    {
        return ['invoices:read', 'invoices:write', 'projects:read'];
    }

    public function may(User $user): bool
    {
        return $user->can('invoices.view') && $user->can('invoices.create');
    }

    public function propose(User $user, Given $given, Context $context): Step
    {
        // The projects the invoices page offers.
        $projects = array_map(fn (array $p): array => Names::option($p['id'], "{$p['number']} {$p['name']}", $p['number'], $p['name']), $this->projects->active());
        // Without a period the one that page offers: the month before.
        $none = ! $given->any('from', 'to');
        $last = now($this->tenant->current()->timezone)->startOfMonth()->subMonth();

        return new Step([
            $context->choice('project', 'project_id', 'invoices:field.project', $given->text('project'), $projects, 'invoices:assistant.no_project'),
            Field::of('period_from', 'invoices:field.from', $none ? $last->toDateString() : $given->text('from'), true, 'day'),
            Field::of('period_to', 'invoices:field.to', $none ? $last->endOfMonth()->toDateString() : $given->text('to'), true, 'day'),
        ], note: (string) __('invoices:assistant.draft'));
    }

    public function run(User $user, array $values): Done
    {
        [$project, $from, $to] = InvoiceController::timeInput(Request::create('/', 'POST', $values));

        return new Done($id = $this->invoices->draftFromTime($project, $from, $to, $user)->id, (string) __('invoices:assistant.made'), route('invoices.show', $id, false));
    }
}
