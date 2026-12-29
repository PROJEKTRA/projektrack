<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Authorization\Permissions;
use App\Automation\AutomationSource;
use App\Automation\Happened;
use App\Domain\Money\Currencies;
use App\I18n\Formats;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\ProjectDirectory;

/** What invoices bring to rules. No step changes an invoice. */
final class InvoiceAutomation extends AutomationSource
{
    public function __construct(private readonly CompanyDirectory $companies, private readonly Formats $formats, private readonly TenantContext $tenant, private readonly ProjectDirectory $projects, private readonly Permissions $permissions) {}

    public function triggers(): array
    {
        $issued = ['invoice.number', 'invoice.customer', 'invoice.amount', 'invoice.open', 'invoice.due'];
        $trigger = fn (string $what, string ...$values): array => ['key' => "invoices.{$what}", 'label' => "invoices:auto.{$what}", 'items' => null, 'permission' => 'invoices.view', 'settings' => [], 'values' => array_values($values)];

        // A draft has no number yet (S-1887).
        return [$trigger('drafted', 'invoice.customer', 'invoice.amount'), $trigger('finalized', ...$issued), $trigger('paid', ...$issued), $trigger('overdue', ...$issued), $trigger('cancelled', 'invoice.number', 'invoice.cancellation', 'invoice.customer', 'invoice.amount')];
    }

    public function fields(string $trigger, User $user, ?string $projectId): array
    {
        $currencies = array_map(fn (string $c): array => ['value' => $c, 'text' => $c], Currencies::allowed($this->tenant->current()->base_currency));

        return [
            ['key' => 'amount', 'label' => 'automation:field.amount', 'kind' => 'money', 'options' => $currencies],
            ...(in_array($trigger, ['invoices.drafted', 'invoices.cancelled'], true) ? [] : [['key' => 'open', 'label' => 'automation:field.open', 'kind' => 'money', 'options' => $currencies]]),
            ...($projectId === null && $this->permissions->allows($user, 'crm.view') ? [['key' => 'customer', 'label' => 'automation:field.customer', 'kind' => 'choices', 'options' => array_map(fn (array $c): array => ['value' => $c['id'], 'text' => $c['name']], $this->companies->choices())]] : []),
            ...($projectId === null ? [['key' => 'project', 'label' => 'automation:field.project', 'kind' => 'choices', 'options' => array_map(fn (array $p): array => ['value' => $p['id'], 'text' => $p['name']], $this->projects->all())]] : []),
        ];
    }

    public function templates(): array
    {
        return [['name' => 'invoices:auto.template.drafts', 'hint' => 'invoices:auto.template.drafts_hint', 'content' => ['trigger' => 'invoices.drafted', 'on' => [], 'query' => '', 'steps' => [
            ['do' => 'automation.notify', 'settings' => ['to' => ['owner'], 'text' => (string) __('invoices:auto.template.drafts_text')]],
        ]]]];
    }

    /** @param string|null $cancellation number of the document that takes it back */
    public function raise(string $what, Invoice $invoice, ?string $actorId = null, ?string $cancellation = null): void
    {
        $format = $this->formats->for(null);
        // A draft keeps no gross amount: it is worked out as on its page, and is not known while its tax is not.
        $draft = $invoice->isDraft() ? app(Invoices::class)->preview(clone $invoice) : null;
        $gross = $draft === null ? $invoice->gross_minor : $draft['rest']['gross_minor'] ?? $draft['totals']?->grossMinor();
        event(new Happened("invoices.{$what}", null, $invoice->project_id, $actorId, [], [
            'invoice.number' => (string) $invoice->number, 'invoice.customer' => $this->companies->names([$invoice->company_id])[$invoice->company_id] ?? '',
            'invoice.amount' => $gross === null ? '' : $format->money($gross, $invoice->currency), 'invoice.open' => $format->money($invoice->openMinor(), $invoice->currency),
            'invoice.due' => $invoice->due_date === null ? '' : $format->day($invoice->due_date->toDateString()), 'invoice.cancellation' => (string) $cancellation,
        ], [
            ...($gross === null ? [] : ['amount' => ['minor' => $gross, 'currency' => $invoice->currency]]), 'open' => ['minor' => $invoice->openMinor(), 'currency' => $invoice->currency],
            'customer' => [$invoice->company_id], 'project' => $invoice->project_id === null ? [] : [$invoice->project_id],
        ]));
    }

    /** The first day an invoice is late; called once a day. */
    public function overdue(): void
    {
        $yesterday = CarbonImmutable::now($this->tenant->current()->timezone)->subDay()->toDateString();
        foreach (Invoice::query()->where('kind', 'invoice')->where('status', 'finalized')->whereRaw('paid_minor < gross_minor + credited_minor')->whereDate('due_date', $yesterday)->orderBy('id')->get() as $invoice) {
            $this->raise('overdue', $invoice);
        }
    }
}
