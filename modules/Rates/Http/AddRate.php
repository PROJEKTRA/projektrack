<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Http;

use App\Assistant\Action;
use App\Assistant\Context;
use App\Assistant\Done;
use App\Assistant\Field;
use App\Assistant\Given;
use App\Assistant\Names;
use App\Assistant\Step;
use App\Documents\Pdf;
use App\I18n\Formats;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Rates\Domain\Rates;

/** "The hour on Website costs 80 from March": the rate the customer of a project pays (S-1864). */
final class AddRate implements Action
{
    public function __construct(private readonly Rates $rates, private readonly CompanyDirectory $companies, private readonly ProjectDirectory $projects, private readonly TenantContext $tenant) {}

    public function key(): string
    {
        return 'add_rate';
    }

    public function module(): string
    {
        return 'rates';
    }

    public function shape(): string
    {
        return '{"action":"add_rate","project":name or number of the project,"rate":number the customer pays,"per":what it is paid for, one of "hour","day","month","with_tax":true when it includes tax,"currency":three letters such as "BAM","start":day it begins}';
    }

    public function takes(): array
    {
        return ['project' => 'name', 'rate' => 'number', 'per' => 'word', 'with_tax' => 'yes', 'currency' => 'currency', 'start' => 'day'];
    }

    public function scopes(): array
    {
        return ['rates:read', 'rates:write', 'projects:read'];
    }

    public function may(User $user): bool
    {
        return $user->can('rates.manage') && $user->can('rates.view_sales');
    }

    public function propose(User $user, Given $given, Context $context): Step
    {
        $projects = array_map(fn (array $p): array => Names::option($p['id'], "{$p['number']} {$p['name']} ({$p['currency']})", $p['number'], $p['name']), $this->projects->active());
        // What a day or a month costs is no rate of an hour, and how many hours a day has is for the person to say.
        $hour = ($given->text('per') ?? 'hour') === 'hour';

        $taxed = $given->yes('with_tax') || $given->doubt('with_tax') !== null;

        return new Step([
            $context->choice('project', 'project', 'rates:assistant.project', $given->text('project'), $projects, 'rates:assistant.no_project')->from($given, 'project'),
            Field::of('rate', 'rates:assistant.rate', $hour && ! $taxed ? $given->text('rate') : null, true, 'amount')->from($given, 'rate'),
            Field::of('currency', 'rates:field.currency', $given->text('currency'), true)->from($given, 'currency'),
            Field::of('valid_from', 'rates:field.valid_from', $given->text('start') ?? ($given->document() ? null : now($this->tenant->current()->timezone)->toDateString()), true, 'day')->from($given, 'start'),
        ], note: implode(' ', array_filter([$hour ? null : __('rates:assistant.not_hour'), $taxed ? __('rates:assistant.with_tax') : null], is_string(...))) ?: null);
    }

    public function run(User $user, array $values): Done
    {
        $rule = RateController::addRule(Request::create('/', 'POST', [...array_intersect_key($values, ['rate' => 0, 'currency' => 0, 'valid_from' => 0]), 'kind' => 'sales', 'scope' => 'project', 'scope_id' => $values['project'] ?? null]), $this->rates, $this->companies, $this->projects, $user);

        return new Done($rule->id, trim(($this->projects->projects([(string) $rule->scope_id])[(string) $rule->scope_id]['name'] ?? '').' '.Pdf::decimal($rule->rate, 2, app(Formats::class)->for($user)->locale)." {$rule->currency}"), route('rates.index', [], false));
    }
}
