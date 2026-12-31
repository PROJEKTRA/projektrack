<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Dashboard\Dashboard;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Invoices\Contracts\IssuedIncome;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\Invoices;
use Modules\Invoices\Domain\Ledger;
use Modules\Invoices\Domain\RecurringInvoice;
use Tests\Support\WebsiteExample;

/*
 * S-1920: the one sum of issued documents, for the dashboard, the chart and the revenue of customers and projects.
 */

beforeEach(fn () => $this->site = new WebsiteExample($this->tenant));

/** @return list<array<string, mixed>> */
function iiSums(string $from = '2027-01-01', string $to = '2027-04-30'): array
{
    return app(IssuedIncome::class)->sums($from, $to);
}

it('counts a credit note and a cancellation in their own month, for the project and contract they correct', function () {
    $invoice = $this->site->invoice('5000.00', $this->site->contract, '2027-01-20');
    $this->travelTo('2027-02-10 09:00:00');
    app(Invoices::class)->credit($invoice->refresh(), [1 => 100_000], 'Less was delivered.', $this->site->lejla);
    $gone = $this->site->invoice('300.00', $this->site->contract, '2027-02-11');
    $this->travelTo('2027-03-02 09:00:00');
    app(Invoices::class)->cancel($gone->refresh(), $this->site->lejla, 'By mistake.');
    // A draft is no income.
    app(Invoices::class)->draft($this->site->company->id, '2027-03-01', '2027-03-02', [['description' => 'Later', 'quantity' => '1', 'unit' => 'flat', 'unit_price' => '999.00', 'rate_class' => 'standard']], $this->site->lejla);

    $of = ['company_id' => $this->site->company->id, 'project_id' => $this->site->project->id, 'contract_id' => null, 'contract_number' => $this->site->contract->number, 'currency' => 'BAM'];
    $expected = [['month' => '2027-01', ...$of, 'net_minor' => 500_000, 'expenses_minor' => 0], ['month' => '2027-02', ...$of, 'net_minor' => -70_000, 'expenses_minor' => 0], ['month' => '2027-03', ...$of, 'net_minor' => -30_000, 'expenses_minor' => 0]];
    expect(iiSums())->toEqualCanonicalizing($expected)
        ->and(array_sum(array_column(iiSums(), 'net_minor')))->toBe(array_sum(array_column(app(Ledger::class)->entries('2027-01-01', '2027-04-30'), 'net_minor')))
        // Asked for the later month alone it still knows what it corrects.
        ->and(iiSums('2027-03-01'))->toEqual([$expected[2]]);
    $amounts = app(IssuedIncome::class)->inCurrency('2027-01-01', '2027-04-30', 'BAM');
    expect($amounts['amounts'])->toEqualCanonicalizing([['2027-01', 500_000], ['2027-02', -100_000], ['2027-02', 30_000], ['2027-03', -30_000]])
        ->and([$amounts['other'], $amounts['converted']])->toBe([false, false]);
});

it('says which part of the net is expenses passed on, also of a credit note', function () {
    $draft = app(Invoices::class)->draft($this->site->company->id, '2027-03-01', '2027-03-31', array_map(fn (string $price): array => ['description' => 'Line', 'quantity' => '1', 'unit' => 'flat', 'unit_price' => $price, 'rate_class' => 'standard'], ['1000.00', '200.00']), $this->site->lejla);
    $this->site->invoice('1.00', null, '2026-01-31');
    $draft->update(['fiscal_reference' => 'FR-X']);
    DB::table('invoice_lines')->where('invoice_id', $draft->id)->where('position', 2)->update(['expense_id' => (string) Str::ulid()]);
    $invoice = app(Invoices::class)->finalizeUnseen($draft->refresh(), $this->site->lejla);
    expect(iiSums()[0])->toMatchArray(['net_minor' => 120_000, 'expenses_minor' => 20_000]);
    app(Invoices::class)->credit($invoice->refresh(), [2 => 5_000], 'Paid by the customer.', $this->site->lejla);
    expect(iiSums()[0])->toMatchArray(['net_minor' => 115_000, 'expenses_minor' => 15_000]);
});

it('names the contract of a monthly invoice', function () {
    $plan = RecurringInvoice::query()->create(['company_id' => $this->site->company->id, 'contract_id' => $this->site->contract->id, 'title' => 'Care', 'starts_on' => '2027-01-01', 'months' => 1, 'in_advance' => true, 'currency' => 'BAM', 'lines' => [], 'created_by' => $this->site->lejla->id]);
    $this->site->invoice('150.00', null, '2027-03-10', ['project_id' => null, 'recurring_invoice_id' => $plan->id]);
    expect(iiSums())->toHaveCount(1)->and(iiSums()[0])->toMatchArray(['project_id' => null, 'contract_id' => $this->site->contract->id, 'contract_number' => null, 'net_minor' => 15_000]);
});

it('converts euros only where their value in marks stands on the document, and says what is left out', function () {
    $euro = $this->site->invoice('100.00', null, '2027-03-10');
    DB::table('invoices')->where('id', $euro->id)->update(['currency' => 'EUR', 'snapshot' => '{"counter":{"currency":"BAM","rate":"1.95583"}}']);
    $this->site->invoice('10.00', null, '2027-03-11');
    expect(app(IssuedIncome::class)->inCurrency('2027-03-01', '2027-03-31', 'BAM'))->toEqual(['amounts' => [['2027-03', 1_000], ['2027-03', 19_558]], 'other' => false, 'converted' => true]);
    DB::table('invoices')->where('id', $euro->id)->update(['snapshot' => '{}']);
    expect(app(IssuedIncome::class)->inCurrency('2027-03-01', '2027-03-31', 'BAM'))->toEqual(['amounts' => [['2027-03', 1_000]], 'other' => true, 'converted' => false])
        ->and(app(IssuedIncome::class)->inCurrency('2027-03-01', '2027-03-31', 'EUR'))->toEqual(['amounts' => [['2027-03', 10_000]], 'other' => true, 'converted' => false]);
});

it('converts a cancellation as the document it takes back, so the pair comes to zero', function (string $first, string $second, int $sum) {
    $euro = $this->site->invoice('100.00', null, '2027-03-10');
    $this->travelTo('2027-03-12 09:00:00');
    $back = app(Invoices::class)->cancel($euro->refresh(), $this->site->lejla, 'By mistake.');
    foreach ([$euro->id => $first, $back->id => $second] as $id => $snapshot) {
        DB::table('invoices')->where('id', $id)->update(['currency' => 'EUR', 'snapshot' => $snapshot]);
    }
    $found = app(IssuedIncome::class)->inCurrency('2027-03-01', '2027-03-31', 'BAM');
    expect(array_sum(array_column($found['amounts'], 1)))->toBe(0)->and(count($found['amounts']))->toBe($sum);
})->with([
    'issued before the counter value was sealed' => ['{}', '{"counter":{"currency":"BAM","rate":"1.95583"}}', 0],
    'both sealed' => ['{"counter":{"currency":"BAM","rate":"1.95583"}}', '{"counter":{"currency":"BAM","rate":"1.95583"}}', 2],
]);

it('counts nothing of another company', function () {
    $this->site->invoice('100.00', null, '2027-03-10');
    app(TenantContext::class)->run(Tenant::factory()->create(), function (): void {
        expect(iiSums())->toBe([])->and(app(IssuedIncome::class)->inCurrency('2027-01-01', '2027-12-31', 'BAM')['amounts'])->toBe([]);
    });
    expect(Invoice::query()->count())->toBe(1);
});

/** @return array<string, mixed>|null the chart of the dashboard, as this person gets it */
function iiChart(User $user): ?array
{
    return collect(app(Dashboard::class)->chartsFor($user))->firstWhere('key', 'invoices.months');
}

it('S-2047 takes a credit note and a cancellation off in the chart, in the month they were issued', function () {
    $this->travelTo('2027-01-20 09:00:00');
    // Before the first document there is nothing to draw.
    expect(iiChart($this->site->lejla))->toBeNull();
    $kept = $this->site->invoice('5000.00', null, '2027-01-20');
    $gone = $this->site->invoice('800.00', null, '2027-01-21');
    $this->travelTo('2027-02-10 09:00:00');
    app(Invoices::class)->credit($kept->refresh(), [1 => 100_000], 'Less was delivered.', $this->site->lejla);
    $this->travelTo('2027-03-02 09:00:00');
    app(Invoices::class)->cancel($gone->refresh(), $this->site->lejla, 'By mistake.');

    $chart = iiChart($this->site->lejla);
    // 5,000.00 + 800.00 in January, -1,000.00 in February, -800.00 in March.
    expect($chart['labels'])->toHaveCount(12)->and($chart['labels'][11])->toBe('2027-03')
        ->and(array_slice($chart['series'][0]['values'], 9))->toBe([580_000, -100_000, -80_000])
        ->and($chart['notes'])->toBe(['invoices:dashboard.chart_note'])
        // The same figure as the result of the period.
        ->and(array_sum($chart['series'][0]['values']))->toBe(app(Dashboard::class)->resultFor($this->site->lejla, '2027-03-02', 'BAM')['totals']['income']);

    // Another currency is left out, and the chart says so.
    $foreign = $this->site->invoice('100.00', null, '2027-03-02');
    DB::table('invoices')->where('id', $foreign->id)->update(['currency' => 'USD', 'snapshot' => '{}']);
    expect(iiChart($this->site->lejla)['series'])->toBe($chart['series'])
        ->and(iiChart($this->site->lejla)['notes'])->toBe(['invoices:dashboard.chart_note', 'core:dashboard.result_other']);
    // In euros with the value in marks on it, it counts: 195.58 more in March.
    DB::table('invoices')->where('id', $foreign->id)->update(['currency' => 'EUR', 'snapshot' => '{"counter":{"currency":"BAM","rate":"1.95583"}}']);
    expect(iiChart($this->site->lejla)['series'][0]['values'][11])->toBe(-60_442)
        ->and(iiChart($this->site->lejla)['notes'])->toBe(['invoices:dashboard.chart_note', 'core:dashboard.result_converted']);

    expect(iiChart(WebsiteExample::person('employee', 'Emir')))->toBeNull();
    app(TenantContext::class)->run(Tenant::factory()->create(), fn () => expect(iiChart(WebsiteExample::person('controller', 'Selma')))->toBeNull());
});
