<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Authorization\RoleManager;
use App\Licensing\InstanceId;
use App\Models\ProjectRole;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\Invoices;
use Modules\Invoices\Domain\Ledger;
use Modules\Invoices\Domain\RecurringInvoice;
use Modules\Projects\Domain\ProjectMember;
use Modules\Rates\Domain\Rates;
use Modules\Timesheets\Domain\TimeEntry;
use Tests\Support\WebsiteExample;

/*
 * S-1920: what was invoiced, what can be, and what is open. 100.00 an hour, in BAM; today is 31.3.2027.
 */

beforeEach(function () {
    $this->site = new WebsiteExample($this->tenant);
    $this->file = sys_get_temp_dir().'/instance-id-'.bin2hex(random_bytes(6));
    app()->bind(InstanceId::class, fn () => new InstanceId($this->file));
    WebsiteExample::business();
    app(TenantModules::class)->enable('controlling');
    // An issued invoice sets the seller; the rest of the test adds to it.
    $this->first = $this->site->invoice('1.00', null, '2026-01-31');
});

afterEach(fn () => @unlink($this->file));

/** @param array<string, string> $query */
function rvAsk(array $query = [], ?User $user = null, array $scopes = ['controlling:read', 'rates:read', 'invoices:read']): TestResponse
{
    WebsiteExample::fresh();
    WebsiteExample::api($user ?? test()->site->lejla, $scopes);

    return test()->getJson('/api/v1/controlling/revenue?'.http_build_query(['from' => '2027-01', 'to' => '2027-04', ...$query]));
}

/** @return array<string, mixed> the row of this name */
function rvRow(?string $name, string $by = 'customer', array $query = [], ?User $user = null): array
{
    $rows = rvAsk(['by' => $by, ...$query], $user)->assertOk()->json('rows');

    return collect($rows)->firstWhere($by === 'month' ? 'id' : 'name', $name) ?? [];
}

/** Approved hours on seven and three days, 70:00 of them on an issued invoice, and 5:00 handed in. */
function rvWorked(): Invoice
{
    foreach (range(1, 10) as $day) {
        test()->site->time(test()->site->build, sprintf('2027-03-%02d', $day), 600);
    }
    test()->site->open(test()->site->build, '2027-03-29', 300);

    return rvBilled('2027-03-01', '2027-03-07');
}

function rvBilled(string $from, string $to, bool $issue = true): Invoice
{
    $draft = app(Invoices::class)->draftFromTime(test()->site->project->id, $from, $to, test()->site->lejla);
    if (! $issue) {
        return $draft;
    }
    $draft->update(['fiscal_reference' => 'FR-TEST-2']);

    return app(Invoices::class)->finalizeUnseen($draft->refresh(), test()->site->lejla);
}

it('says what is invoiced, what is approved and not invoiced, and about how much is not approved yet', function () {
    rvWorked();
    $row = ['currency' => 'BAM', 'invoiced_minor' => 700_000, 'expenses_minor' => 0, 'open_minor' => 300_000, 'open_minutes' => 1_800, 'draft_minutes' => 0, 'without_rate_minutes' => 0, 'agreed_minutes' => 0, 'submitted_minor' => 50_000, 'submitted_minutes' => 300, 'submitted_without_rate_minutes' => 0, 'submitted_agreed_minutes' => 0];
    expect(rvRow('Demo d.o.o.'))->toBe(['id' => $this->site->company->id, 'name' => 'Demo d.o.o.', ...$row])
        ->and(rvRow('Website', 'project'))->toBe(['id' => $this->site->project->id, 'name' => 'Website', ...$row])
        ->and(rvRow('2027-03', 'month'))->toMatchArray($row)
        ->and(rvRow('2027-02', 'month'))->toMatchArray(['invoiced_minor' => 0, 'open_minor' => 0, 'submitted_minor' => 0]);
    expect(rvAsk()->json())->toMatchArray(['from' => '2027-01', 'to' => '2027-04', 'by' => 'customer', 'sums' => [['currency' => 'BAM', ...array_diff_key($row, ['currency' => 1])]]])
        ->and(rvAsk()->json('total'))->toMatchArray(['currency' => 'BAM', 'invoiced_minor' => 700_000, 'open_minor' => 300_000, 'submitted_minor' => 50_000, 'converted' => false, 'missing' => []]);
    // The hours behind it, by work package and without people.
    expect(rvAsk(['by' => 'project', 'project_id' => $this->site->project->id])->json('packages'))->toBe([['id' => $this->site->build->id, 'name' => 'Build', 'currency' => 'BAM', 'open_minor' => 300_000, 'open_minutes' => 1_800, 'draft_minutes' => 0, 'without_rate_minutes' => 0, 'agreed_minutes' => 0, 'submitted_minor' => 50_000, 'submitted_minutes' => 300, 'submitted_without_rate_minutes' => 0, 'submitted_agreed_minutes' => 0]]);
});

it('counts a credit note in the month it was issued, and all of it equals the export of the accounting', function () {
    $invoice = $this->site->invoice('5000.00', $this->site->contract, '2027-01-20');
    $this->travelTo('2027-02-10 09:00:00');
    app(Invoices::class)->credit($invoice->refresh(), [1 => 100_000], 'Less was delivered.', $this->site->lejla);
    $gone = $this->site->invoice('300.00', $this->site->contract, '2027-02-11');
    $this->travelTo('2027-03-02 09:00:00');
    app(Invoices::class)->cancel($gone->refresh(), $this->site->lejla, 'By mistake.');
    $this->travelTo('2027-03-31 09:00:00');
    $of = fn (string $month): int => rvRow($month, 'month')['invoiced_minor'];
    expect([$of('2027-01'), $of('2027-02'), $of('2027-03')])->toBe([500_000, -100_000 + 30_000, -30_000]);
    $export = array_sum(array_column(app(Ledger::class)->entries('2027-01-01', '2027-04-30'), 'net_minor'));
    expect(rvAsk()->json('sums.0.invoiced_minor'))->toBe($export)->toBe(400_000);
});

it('counts a down payment and its final invoice once', function () {
    config(['projektrack.down_payments' => ['BA' => ['registered']]]);
    $down = app(Invoices::class)->downPayment($this->site->company->id, $this->site->project->id, 'BAM', ['standard' => 200_000], null, 200_000, 'C-1', $this->site->lejla);
    $down->update(['fiscal_reference' => 'FR-D']);
    $down = app(Invoices::class)->finalizeUnseen($down->refresh(), $this->site->lejla)->refresh();
    app(Invoices::class)->pay($down, '2027-03-31', $down->gross_minor, null, $this->site->lejla);
    $final = app(Invoices::class)->draft($this->site->company->id, '2027-03-31', '2027-03-31', [['description' => 'Work', 'quantity' => '1', 'unit' => 'flat', 'unit_price' => '10000.00', 'rate_class' => 'standard']], $this->site->lejla);
    $final->update(['project_id' => $this->site->project->id, 'contract_number' => 'C-1', 'fiscal_reference' => 'FR-E']);
    app(Invoices::class)->takeOff($final->refresh(), [$down->id], $this->site->lejla);
    app(Invoices::class)->finalizeUnseen($final->refresh(), $this->site->lejla);
    expect(rvRow('Demo d.o.o.')['invoiced_minor'])->toBe(1_000_000);
});

it('gives time on an agreed price no value, only its hours', function () {
    $fixed = $this->site->contract('C-2', 'fixed_price', ['budget_minor' => 1_200_000]);
    $this->site->invoice('6000.00', $fixed, '2027-03-10');
    $package = $this->site->package('Shop', 6_000, contract: $fixed);
    foreach (['2027-03-08', '2027-03-09'] as $day) {
        $this->site->time($package, $day, 600);
    }
    $this->site->open($package, '2027-03-10', 60);
    expect(rvRow('Demo d.o.o.'))->toMatchArray(['invoiced_minor' => 600_000, 'open_minor' => 0, 'open_minutes' => 0, 'agreed_minutes' => 1_200, 'submitted_minor' => 0, 'submitted_minutes' => 0, 'submitted_agreed_minutes' => 60]);
});

it('counts hours on a draft as not invoiced and marks them, and a cancelled invoice gives them back', function () {
    rvWorked();
    rvBilled('2027-03-08', '2027-03-10', issue: false);
    expect(rvRow('Demo d.o.o.'))->toMatchArray(['invoiced_minor' => 700_000, 'open_minor' => 300_000, 'draft_minutes' => 1_800]);
    app(Invoices::class)->cancel(Invoice::query()->where('net_minor', 700_000)->sole(), $this->site->lejla, 'By mistake.');
    expect(rvRow('Demo d.o.o.'))->toMatchArray(['invoiced_minor' => 0, 'open_minor' => 1_000_000, 'draft_minutes' => 1_800]);
});

it('names hours without a rate and leaves them out of the value', function () {
    $this->site->time($this->site->build, '2027-03-08', 60);
    // The only rate ends before the next day.
    DB::table('rate_rules')->update(['valid_to' => '2027-03-08']);
    $this->site->time($this->site->build, '2027-03-09', 120);
    $this->site->open($this->site->build, '2027-03-10', 180);
    expect(rvRow('Demo d.o.o.'))->toMatchArray(['open_minor' => 10_000, 'open_minutes' => 180, 'without_rate_minutes' => 120, 'submitted_minor' => 0, 'submitted_minutes' => 180, 'submitted_without_rate_minutes' => 180]);
    // The rate of the day counts, also one that begins later or is set for this one entry.
    app(Rates::class)->add('tenant', null, '80', 'BAM', '2027-03-10', $this->site->lejla);
    expect(rvRow('Demo d.o.o.')['submitted_minor'])->toBe(24_000);
    app(Rates::class)->setEntryRate(TimeEntry::query()->where('status', 'submitted')->sole()->id, '50', 'BAM', 'Agreed for this day', $this->site->lejla);
    expect(rvRow('Demo d.o.o.')['submitted_minor'])->toBe(15_000);
});

it('shows expenses passed on apart from the work', function () {
    $draft = app(Invoices::class)->draft($this->site->company->id, '2027-03-01', '2027-03-31', array_map(fn (string $price): array => ['description' => 'Line', 'quantity' => '1', 'unit' => 'flat', 'unit_price' => $price, 'rate_class' => 'standard'], ['1000.00', '200.00']), $this->site->lejla);
    $draft->update(['project_id' => $this->site->project->id, 'fiscal_reference' => 'FR-X']);
    DB::table('invoice_lines')->where('invoice_id', $draft->id)->where('position', 2)->update(['expense_id' => (string) Str::ulid()]);
    $invoice = app(Invoices::class)->finalizeUnseen($draft->refresh(), $this->site->lejla);
    expect(rvRow('Demo d.o.o.'))->toMatchArray(['invoiced_minor' => 100_000, 'expenses_minor' => 20_000]);
    app(Invoices::class)->credit($invoice->refresh(), [2 => 20_000], 'Paid by the customer.', $this->site->lejla);
    expect(rvRow('Demo d.o.o.'))->toMatchArray(['invoiced_minor' => 100_000, 'expenses_minor' => 0]);
});

it('puts an invoice to the project of its contract, and one without any to none', function () {
    $this->site->invoice('100.00', $this->site->contract, '2027-03-10', ['project_id' => null]);
    $free = $this->site->invoice('40.00', null, '2027-03-11', ['project_id' => null]);
    $this->travelTo('2027-03-12 09:00:00');
    app(Invoices::class)->credit($free->refresh(), [1 => 1_000], 'Less was delivered.', $this->site->lejla);
    expect(rvRow('Website', 'project')['invoiced_minor'])->toBe(10_000)->and(rvRow(null, 'project'))->toMatchArray(['id' => null, 'invoiced_minor' => 3_000]);
});

it('keeps currencies apart and adds them only at a rate', function () {
    $euro = $this->site->customer('Euro GmbH', 'EUR');
    $shop = $this->site->project('P-00002', 'Shop', ['currency' => 'EUR'], $euro);
    app(Rates::class)->add('project', $shop->id, '50', 'EUR', '2026-01-01', $this->site->lejla);
    $this->site->time($this->site->package('Work', project: $shop), '2027-03-10', 600);
    $this->site->time($this->site->build, '2027-03-10', 60);
    expect(array_column(rvAsk()->json('sums'), 'open_minor', 'currency'))->toBe(['BAM' => 10_000, 'EUR' => 50_000])
        // 500.00 euros are 977.92 marks at the fixed rate.
        ->and(rvAsk()->json('total'))->toMatchArray(['currency' => 'BAM', 'open_minor' => 107_792, 'converted' => true, 'rates' => [['currency' => 'EUR', 'rate' => '1.95583', 'date' => null]]]);
});

it('shows only the projects in which a person may see invoices and values, also in the sums', function () {
    rvWorked();
    $shop = $this->site->project('P-00002', 'Shop');
    $this->site->time($this->site->package('Work', project: $shop), '2027-03-10', 60);
    $this->site->invoice('40.00', null, '2027-03-11', ['project_id' => null]);
    // Emir has no right, Selma leads and may not see invoices.
    foreach ([$this->site->emir, $this->site->selma] as $user) {
        rvAsk(user: $user)->assertForbidden();
        $this->actingAs($user->fresh())->get('/controlling/revenue')->assertForbidden();
    }
    $role = ProjectRole::query()->create(['key' => 'rv_money', 'name' => 'Money'])->refresh();
    app(RoleManager::class)->grantInProject($role, ['projects.view', 'controlling.view', 'invoices.view', 'rates.view_sales']);
    ProjectMember::query()->where('project_id', $shop->id)->where('user_id', $this->site->selma->id)->update(['project_role_id' => $role->id]);
    $mine = rvAsk(['by' => 'project'], $this->site->selma)->assertOk()->json();
    expect($mine['whole'])->toBeFalse()->and(rvAsk()->json('whole'))->toBeTrue()->and(array_column($mine['rows'], 'name'))->toBe(['Shop'])->and($mine['sums'][0])->toMatchArray(['invoiced_minor' => 0, 'open_minor' => 10_000])
        ->and(rvAsk(['project_id' => $this->site->project->id], $this->site->selma)->status())->toBe(404);
    // A token needs the scopes for values and invoices as well.
    rvAsk(scopes: ['controlling:read', 'rates:read'])->assertForbidden();
    rvAsk(scopes: ['controlling:read', 'invoices:read'])->assertForbidden();
});

it('counts nothing of another company', function () {
    rvWorked();
    $other = Tenant::factory()->create();
    [$project, $company] = app(TenantContext::class)->run($other, function () use ($other): array {
        $theirs = new WebsiteExample($other);
        $theirs->time($theirs->build, '2027-03-10', 60);

        return [$theirs->project->id, $theirs->company->id];
    });
    app(TenantContext::class)->set($this->tenant);
    expect(rvAsk()->json('rows'))->toHaveCount(1)->and(rvAsk()->json('sums.0.open_minor'))->toBe(300_000)
        ->and(rvAsk(['project_id' => $project])->status())->toBe(404)->and(rvAsk(['customer_id' => $company])->status())->toBe(404);
});

it('shows who holds the hours today, also of a period that is over', function () {
    foreach (range(11, 17) as $day) {
        $this->site->time($this->site->build, "2027-01-{$day}", 600);
    }
    $this->travelTo('2027-02-15 09:00:00');
    $invoice = rvBilled('2027-01-01', '2027-01-31');
    $this->travelTo('2027-03-03 09:00:00');
    app(Invoices::class)->cancel($invoice->refresh(), $this->site->lejla, 'By mistake.');
    expect(rvRow('Demo d.o.o.', query: ['to' => '2027-02']))->toMatchArray(['invoiced_minor' => 700_000, 'open_minor' => 700_000])
        ->and(rvRow('Demo d.o.o.', query: ['to' => '2027-03']))->toMatchArray(['invoiced_minor' => 0, 'open_minor' => 700_000]);
});

it('names approved hours from before the period that no invoice holds, and time not handed in counts nowhere', function () {
    $this->site->time($this->site->build, '2026-03-10', 600);
    $this->site->time($this->site->build, '2027-03-10', 60);
    // Of an agreed price it brings nothing, also when it is old.
    $this->site->time($this->site->package('Shop', contract: $this->site->contract('C-2', 'fixed_price')), '2026-03-11', 60);
    foreach (['draft', 'rejected'] as $status) {
        $this->site->open($this->site->build, '2027-03-11', 300)->forceFill(['status' => $status])->save();
    }
    expect(rvAsk()->json())->toMatchArray(['earlier_minutes' => 600])->and(rvAsk()->json('sums.0'))->toMatchArray(['open_minor' => 10_000, 'submitted_minutes' => 0]);
});

it('keeps an invoice with the customer it was written for when the project goes to another one', function () {
    $this->site->invoice('5000.00', null, '2027-02-10');
    $this->site->time($this->site->build, '2027-03-10', 60);
    $other = $this->site->customer('Nova d.o.o.');
    $this->site->project->update(['company_id' => $other->id]);
    $first = $this->site->company->id;
    expect(rvRow('Demo d.o.o.'))->toMatchArray(['invoiced_minor' => 500_000, 'open_minor' => 0])->and(rvRow('Demo d.o.o.', query: ['customer_id' => $first]))->toMatchArray(['invoiced_minor' => 500_000])
        ->and(rvRow('Website', 'project', ['customer_id' => $first]))->toMatchArray(['invoiced_minor' => 500_000, 'open_minor' => 0])
        ->and(rvRow('Website', 'project', ['customer_id' => $other->id]))->toMatchArray(['invoiced_minor' => 0, 'open_minor' => 10_000]);
});

it('puts a monthly invoice to the project of its contract, also after the project went to another customer', function () {
    $plan = RecurringInvoice::query()->create(['company_id' => $this->site->company->id, 'contract_id' => $this->site->contract->id, 'title' => 'Care', 'starts_on' => '2027-01-01', 'months' => 1, 'in_advance' => true, 'currency' => 'BAM', 'lines' => [], 'created_by' => $this->site->lejla->id]);
    $this->site->invoice('500.00', null, '2027-03-10', ['project_id' => null, 'recurring_invoice_id' => $plan->id]);
    $this->site->project->update(['company_id' => $this->site->customer('Nova d.o.o.')->id]);
    expect(rvRow('Website', 'project'))->toMatchArray(['invoiced_minor' => 50_000])
        ->and(rvAsk(['project_id' => $this->site->project->id])->json('sums.0.invoiced_minor'))->toBe(50_000);
});

it('expects handed-in time at the rate of its day and as it is rounded today', function () {
    DB::table('rate_rules')->where('kind', 'sales')->update(['valid_to' => '2027-03-14']);
    app(Rates::class)->add('tenant', null, '120', 'BAM', '2027-03-15', $this->site->lejla);
    $this->site->open($this->site->build, '2027-03-10', 600);
    expect(rvRow('Demo d.o.o.')['submitted_minor'])->toBe(100_000);
    $this->site->open($this->site->build, '2027-03-11', 50);
    $this->site->contract->update(['rounding_minutes' => 15]);
    expect(rvRow('Demo d.o.o.'))->toMatchArray(['submitted_minor' => 110_000, 'submitted_minutes' => 660]);
});

it('rounds each month by itself, and follows the kind of contract of today', function () {
    foreach (['2027-02-10', '2027-03-10'] as $day) {
        $this->site->time($this->site->build, $day, 20);
    }
    expect(rvRow('Demo d.o.o.')['open_minor'])->toBe(3_333 * 2);
    $this->site->contract->update(['contract_type' => 'fixed_price']);
    expect(rvRow('Demo d.o.o.'))->toMatchArray(['open_minor' => 0, 'agreed_minutes' => 40]);
});

it('takes whole months of two years at most, and shows the page', function () {
    rvAsk(['from' => '2025-01', 'to' => '2027-01'])->assertUnprocessable()->assertJsonValidationErrors('to');
    rvAsk(['from' => '2027-04', 'to' => '2027-03'])->assertUnprocessable();
    rvAsk(['from' => '2027-13'])->assertUnprocessable();
    rvAsk(['by' => 'person'])->assertUnprocessable();
    rvWorked();
    $page = $this->actingAs($this->site->lejla->fresh())->get('/controlling/revenue')->assertOk()->inertiaProps();
    // Without a choice the last three months.
    expect($page['revenue'])->toMatchArray(['from' => '2027-01', 'to' => '2027-03', 'by' => 'customer'])->and($page['revenue']['rows'][0]['open_minor'])->toBe(300_000)->and($page['canInvoice'])->toBeTrue();
    app(TenantModules::class)->disable('controlling');
    WebsiteExample::fresh();
    $this->get('/controlling/revenue')->assertNotFound();
});

it('has nothing to show in a new company', function () {
    expect(rvAsk(['from' => '2027-02', 'to' => '2027-03'])->json())->toMatchArray(['rows' => [], 'sums' => []]);
});
