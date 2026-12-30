<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Authorization\Permissions;
use App\Automation\AutomationSource;
use App\Automation\Happened;
use App\Domain\Money\Currencies;
use App\I18n\Formats;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Modules\Crm\Contracts\CompanyDirectory;

/** What quotes bring to rules (S-1885). No step changes a quote. */
final class QuoteAutomation extends AutomationSource
{
    /** How long before the last day of an offer nobody answered. */
    private const int DAYS_BEFORE = 3;

    /** Days a server may have been off without an ended offer being missed. */
    private const int DAYS_AFTER = 7;

    public function __construct(private readonly CompanyDirectory $companies, private readonly Formats $formats, private readonly TenantContext $tenant, private readonly Permissions $permissions) {}

    public function triggers(): array
    {
        return array_map(fn (string $what): array => ['key' => "quotes.{$what}", 'label' => "quotes:auto.{$what}", 'items' => null, 'permission' => 'quotes.view', 'settings' => [], 'values' => ['quote.number', 'quote.customer', 'quote.amount', 'quote.until', 'quote.decided_by']], ['sent', 'accepted', 'declined', 'ending', 'ended']);
    }

    public function fields(string $trigger, User $user, ?string $projectId): array
    {
        return [
            ['key' => 'net', 'label' => 'automation:field.net', 'kind' => 'money', 'options' => array_map(fn (string $c): array => ['value' => $c, 'text' => $c], Currencies::allowed($this->tenant->current()->base_currency))],
            ...($projectId === null && $this->permissions->allows($user, 'crm.view') ? [['key' => 'customer', 'label' => 'automation:field.customer', 'kind' => 'choices', 'options' => array_map(fn (array $c): array => ['value' => $c['id'], 'text' => $c['name']], $this->companies->choices())]] : []),
        ];
    }

    public function templates(): array
    {
        $template = fn (string $key, string $trigger, array $to): array => ['name' => "quotes:auto.template.{$key}", 'hint' => "quotes:auto.template.{$key}_hint", 'content' => ['trigger' => $trigger, 'on' => [], 'query' => '', 'steps' => [
            ['do' => 'automation.notify', 'settings' => ['to' => $to, 'text' => (string) __("quotes:auto.template.{$key}_text")]],
        ]]];

        return [$template('ask', 'quotes.ending', ['owner']), $template('accepted', 'quotes.accepted', [])];
    }

    public function raise(string $what, Quote $quote, QuoteVersion $version, ?string $actorId = null): void
    {
        $format = $this->formats->for(null);
        event(new Happened("quotes.{$what}", null, $quote->project_id, $actorId, [], [
            'quote.number' => $quote->number.($version->version > 1 ? " v{$version->version}" : ''), 'quote.customer' => $this->companies->names([$quote->company_id])[$quote->company_id] ?? '',
            'quote.amount' => $format->money($version->net_minor, $quote->currency), 'quote.until' => $format->day($version->valid_until->toDateString()), 'quote.decided_by' => (string) $version->decided_name,
        ], ['net' => ['minor' => $version->net_minor, 'currency' => $quote->currency], 'customer' => [$quote->company_id]]));
    }

    /** Offers without an answer that end in three days or have ended; called once a day, and each version is told once. */
    public function ending(): void
    {
        $today = CarbonImmutable::parse(app(Quotes::class)->today(), 'UTC');
        $day = fn (int $days): string => $today->addDays($days)->toDateString();
        foreach (['ending' => [$day(0), $day(self::DAYS_BEFORE)], 'ended' => [$day(-self::DAYS_AFTER), $day(-1)]] as $what => [$from, $to]) {
            foreach (Quotes::unanswered($from, $to)->whereNull("{$what}_told_on")->get() as $version) {
                // Marked first: one that cannot be marked would start the rules every day.
                $version->forceFill(["{$what}_told_on" => $day(0)])->save();
                $this->raise($what, $version->quote, $version);
            }
        }
    }
}
