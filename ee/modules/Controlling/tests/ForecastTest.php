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
use Illuminate\Testing\TestResponse;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\Invoices;
use Modules\Invoices\Domain\RecurringInvoice;
use Modules\Invoices\Domain\RecurringInvoices;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\ProjectMember;
use Modules\Quotes\Domain\Quote;
use Modules\Quotes\Domain\QuoteVersion;
use Modules\Rates\Domain\Rates;
use Tests\Support\WebsiteExample;

/*
 * S-2032: what will probably be invoiced in the next six months, and why. Today is 31.3.2027; 100.00 an hour, in BAM.
 */

beforeEach(function () {
    $this->site = new WebsiteExample($this->tenant);
    $this->file = sys_get_temp_dir().'/instance-id-'.bin2hex(random_bytes(6));
    app()->bind(InstanceId::class, fn () => new InstanceId($this->file));
    WebsiteExample::business();
    app(TenantModules::class)->enable('controlling');
    app(TenantModules::class)->enable('quotes');
    // An issued invoice sets the seller; it is of no project.
    $this->site->invoice('1.00', null, '2026-01-31', ['project_id' => null]);
});

afterEach(fn () => @unlink($this->file));

/** @param array<string, string> $query */
function fcAsk(array $query = [], ?User $user = null, array $scopes = ['controlling:read', 'rates:read', 'invoices:read', 'quotes:read']): TestResponse
{
    WebsiteExample::fresh();
    WebsiteExample::api($user ?? test()->site->lejla, $scopes);

    return test()->getJson('/api/v1/controlling/revenue/forecast?'.http_build_query($query));
}

/** @return array<string, mixed> */
function fcMonth(string $month): array
{
    return collect(fcAsk()->assertOk()->json('rows'))->firstWhere('month', $month) ?? [];
}

/** 100:00 hours of Website are approved, 70:00 of them invoiced; 40:00 of Build and 20:00 of Launch are left. */
function fcWorked(): void
{
    foreach (range(1, 5) as $day) {
        test()->site->time(test()->site->design, "2027-03-0{$day}", 480);
    }
    foreach ([15, 16, 17, 18, 19, 22] as $day) {
        test()->site->time(test()->site->build, "2027-03-{$day}", 600);
    }
    fcBill('2027-03-01', '2027-03-17');
}

function fcBill(string $from, string $to): void
{
    $draft = app(Invoices::class)->draftFromTime(test()->site->project->id, $from, $to, test()->site->lejla);
    $draft->update(['fiscal_reference' => 'FR-'.$to]);
    app(Invoices::class)->finalizeUnseen($draft->refresh(), test()->site->lejla);
}

/** @param array<string, mixed> $values */
function fcPlan(array $values = [], string $price = '500.00'): RecurringInvoice
{
    return RecurringInvoice::query()->create(['company_id' => test()->site->company->id, 'title' => 'Care', 'starts_on' => '2027-04-15', 'months' => 1, 'in_advance' => true, 'currency' => 'BAM', 'lines' => [['description' => 'Care', 'quantity' => '1', 'unit' => 'flat', 'unit_price' => $price, 'rate_class' => 'standard']], 'created_by' => test()->site->lejla->id, ...$values]);
}

it('adds what is approved, repeated and planned in the month it comes, and that is what is invoiced then', function () {
    fcWorked();
    fcPlan(['ends_on' => '2027-05-14']);
    $april = ['month' => '2027-04', 'currency' => 'BAM', 'approved_minor' => 300_000, 'repeated_minor' => 50_000, 'planned_minor' => 600_000, 'agreed_minor' => 0, 'late_minor' => 0, 'sum_minor' => 950_000];
    $answer = fcAsk()->assertOk()->json();
    expect($answer['months'])->toBe(['2027-04', '2027-05', '2027-06', '2027-07', '2027-08', '2027-09'])->and($answer['rows'][0])->toBe($april)
        ->and($answer['rows'][1])->toMatchArray(['month' => '2027-05', 'sum_minor' => 0])
        ->and($answer['sums'])->toBe([['currency' => 'BAM', ...array_diff_key($april, ['month' => 1, 'currency' => 1])]])
        ->and($answer['total'])->toMatchArray(['currency' => 'BAM', 'minor' => 950_000, 'converted' => false, 'missing' => []])->and($answer['total']['months'][0])->toBe(['month' => '2027-04', 'minor' => 950_000]);

    // April as it was planned, invoiced on its last day.
    $this->travelTo('2027-04-15 09:00:00');
    app(RecurringInvoices::class)->run();
    $this->travelTo('2027-04-30 09:00:00');
    foreach (['2027-04-05', '2027-04-06', '2027-04-07', '2027-04-08'] as $day) {
        $this->site->time($this->site->build, $day, 600);
    }
    foreach (['2027-04-12', '2027-04-13'] as $day) {
        $this->site->time($this->site->launch, $day, 600);
    }
    fcBill('2027-03-01', '2027-04-30');
    $care = Invoice::query()->whereNotNull('recurring_invoice_id')->sole();
    $care->update(['fiscal_reference' => 'FR-C']);
    app(Invoices::class)->finalizeUnseen($care->refresh(), $this->site->lejla);
    expect($this->getJson('/api/v1/controlling/revenue?from=2027-04&to=2027-04')->json('sums.0.invoiced_minor'))->toBe($april['sum_minor'])
        ->and(fcAsk()->json('sums'))->toBe([]);
});

it('expects the rest of an agreed price in the month its contract ends, and not its hours', function () {
    $fixed = $this->site->contract('C-2', 'fixed_price', ['budget_minor' => 1_200_000, 'end_date' => '2027-06-30']);
    $this->site->invoice('6000.00', $fixed, '2027-03-10');
    $this->site->package('Shop', 6_000, from: '2027-04-01', to: '2027-06-30', contract: $fixed);
    expect(fcMonth('2027-06'))->toMatchArray(['agreed_minor' => 600_000, 'planned_minor' => 0, 'sum_minor' => 600_000]);
    // Without an end nobody knows the month: it stands beside.
    $fixed->update(['end_date' => null]);
    expect(fcAsk()->json('beside.agreed'))->toBe([['currency' => 'BAM', 'minor' => 600_000]])->and(fcMonth('2027-06')['agreed_minor'])->toBe(0);
});

it('counts maintenance with a monthly invoice once a month, up to the end of its contract', function () {
    $care = $this->site->contract('C-3', 'maintenance', ['budget_minor' => 600_000, 'end_date' => '2027-07-31']);
    $this->site->package('Care', 6_000, from: '2027-04-01', to: '2027-09-30', contract: $care);
    fcPlan(['contract_id' => $care->id, 'starts_on' => '2027-04-01']);
    foreach (['2027-04' => 50_000, '2027-07' => 50_000, '2027-08' => 0] as $month => $minor) {
        // Design is late, Build and Launch are planned for April.
        expect(fcMonth($month))->toMatchArray(['repeated_minor' => $minor, 'agreed_minor' => 0, 'planned_minor' => $month === '2027-04' ? 1_600_000 : 0]);
    }
});

it('puts what is late into the first month and marks it, also a draft that waits', function () {
    $this->site->package('Texts', 600, from: '2027-03-22', to: '2027-03-26');
    fcPlan(['starts_on' => '2027-03-15', 'ends_on' => '2027-04-14']);
    expect(fcMonth('2027-04'))->toMatchArray(['repeated_minor' => 50_000, 'late_minor' => 100_000 + 50_000 + 400_000]);
    app(RecurringInvoices::class)->run();
    expect(fcMonth('2027-04'))->toMatchArray(['repeated_minor' => 50_000]);
});

it('takes a down payment off the work it was paid for until an invoice does', function () {
    config(['projektrack.down_payments' => ['BA' => ['registered']]]);
    DB::table('work_packages')->update(['status' => 'closed']);
    foreach (range(1, 10) as $day) {
        $this->site->time($this->site->build, sprintf('2027-03-%02d', $day), 600);
    }
    $down = app(Invoices::class)->downPayment($this->site->company->id, $this->site->project->id, 'BAM', ['standard' => 200_000], null, 200_000, 'C-1', $this->site->lejla);
    $down->update(['fiscal_reference' => 'FR-D']);
    $down = app(Invoices::class)->finalizeUnseen($down->refresh(), $this->site->lejla);
    expect(fcMonth('2027-04'))->toMatchArray(['approved_minor' => 800_000, 'sum_minor' => 800_000]);
    // Given back in part, less of it is left to take off.
    app(Invoices::class)->credit($down->refresh(), [1 => 50_000], 'Less was agreed.', $this->site->lejla);
    expect(fcMonth('2027-04')['approved_minor'])->toBe(850_000);
});

it('spreads planned hours over the working days that are left, at the rate of the day', function () {
    DB::table('work_packages')->update(['status' => 'closed']);
    DB::table('rate_rules')->where('kind', 'sales')->update(['valid_to' => '2027-05-04']);
    app(Rates::class)->add('tenant', null, '120', 'BAM', '2027-05-05', $this->site->lejla);
    // Six working days are left, two in April and four in May: 1 and 2 May are free. The rate rises on 5 May.
    $this->site->package('Texts', 1_201, from: '2027-04-29', to: '2027-05-06');
    $april = fcMonth('2027-04')['planned_minor'];
    $may = fcMonth('2027-05')['planned_minor'];
    expect($april)->toBe(66_667)->and($may)->toBe(66_667 + 80_200);
});

it('names hours without a rate and hours without days, and gives them no value', function () {
    DB::table('rate_rules')->where('kind', 'sales')->update(['valid_to' => '2027-03-31']);
    DB::table('work_packages')->update(['status' => 'closed']);
    $this->site->package('Launch', 1_200, from: '2027-04-12', to: '2027-04-14');
    $this->site->package('Some day', 300);
    expect(fcAsk()->json('beside'))->toMatchArray(['without_rate_minutes' => 1_200, 'without_days_minutes' => 300])->and(fcAsk()->json('sums'))->toBe([]);
});

it('keeps quotes beside the total: open ones, and accepted ones without a project', function () {
    $quote = function (string $number, string $status, int $minor, array $values = [], string $until = '2027-04-30'): void {
        $quote = Quote::query()->create(['number' => $number, 'title' => 'Shop', 'company_id' => $this->site->company->id, 'currency' => 'BAM', 'created_by' => $this->site->lejla->id, ...$values]);
        QuoteVersion::query()->create(['quote_id' => $quote->id, 'version' => 1, 'status' => $status, 'valid_until' => $until, 'discount_ppm' => 0, 'net_minor' => $minor]);
    };
    $quote('Q-1', 'sent', 800_000);
    $quote('Q-2', 'accepted', 300_000);
    $quote('Q-3', 'accepted', 70_000, ['project_id' => $this->site->project->id]);
    $quote('Q-4', 'sent', 10_000, until: '2027-03-30');
    $quote('Q-5', 'draft', 20_000);
    $answer = fcAsk()->json();
    expect($answer['quotes'])->toBe(['open' => [['currency' => 'BAM', 'count' => 1, 'minor' => 800_000]], 'accepted' => [['currency' => 'BAM', 'count' => 1, 'minor' => 300_000]]])
        ->and($answer['total']['minor'])->toBe(1_600_000)
        ->and(fcAsk(scopes: ['controlling:read', 'rates:read', 'invoices:read'])->json('quotes'))->toBeNull();
});

it('is there only for who may see invoices, and tells nothing of another company', function () {
    foreach ([$this->site->emir, $this->site->selma] as $user) {
        fcAsk(user: $user)->assertForbidden();
        $this->actingAs($user->fresh())->get('/controlling/revenue/forecast')->assertForbidden();
    }
    $other = Tenant::factory()->create();
    $project = app(TenantContext::class)->run($other, fn (): string => (new WebsiteExample($other))->project->id);
    app(TenantContext::class)->set($this->tenant);
    fcAsk(['project_id' => $project])->assertNotFound();
    expect(fcAsk()->json('sums.0.planned_minor'))->toBe(1_600_000)
        // One project alone, without what belongs to no project.
        ->and(fcPlan()->exists)->toBeTrue()->and(fcAsk(['project_id' => $this->site->project->id])->json('sums.0'))->toMatchArray(['planned_minor' => 1_600_000, 'repeated_minor' => 0]);
    $page = $this->actingAs($this->site->lejla->fresh())->get('/controlling/revenue/forecast')->assertOk()->inertiaProps();
    expect($page['forecast']['sums'][0]['repeated_minor'])->toBe(300_000);
});

it('leaves out agreed prices of a project whose budget one may not see, and says so', function () {
    $this->site->contract('C-2', 'fixed_price', ['budget_minor' => 1_200_000, 'end_date' => '2027-06-30']);
    $role = ProjectRole::query()->create(['key' => 'fc_money', 'name' => 'Money'])->refresh();
    app(RoleManager::class)->grantInProject($role, ['projects.view', 'controlling.view', 'invoices.view', 'rates.view_sales']);
    ProjectMember::query()->where('project_id', $this->site->project->id)->where('user_id', $this->site->selma->id)->update(['project_role_id' => $role->id]);
    fcPlan();
    $answer = fcAsk(user: $this->site->selma)->assertOk()->json();
    expect($answer['sums'][0])->toMatchArray(['agreed_minor' => 0, 'repeated_minor' => 0, 'planned_minor' => 1_600_000])->and($answer['beside']['agreed_hidden'])->toBeTrue()->and($answer['quotes'])->toBeNull();
});

it('says nothing is expected when nothing is', function () {
    DB::table('work_packages')->update(['status' => 'closed']);
    Contract::query()->update(['status' => 'closed']);
    expect(fcAsk()->json())->toMatchArray(['sums' => [], 'beside' => ['without_rate_minutes' => 0, 'without_days_minutes' => 0, 'agreed' => [], 'agreed_hidden' => false]]);
});

it('looks up the invoice of each entry, and does not read all of them through for each one', function () {
    fcWorked();
    $asked = null;
    DB::listen(function ($query) use (&$asked): void {
        $asked = str_contains($query->sql, 'month_place') ? $query : $asked;
    });
    fcAsk()->assertOk();
    $plan = collect(DB::select('explain query plan '.$asked->sql, $asked->bindings))->pluck('detail');
    expect($plan->filter(fn (string $step): bool => str_starts_with($step, 'SCAN') || str_starts_with($step, 'MATERIALIZE'))->values()->all())->toBe([]);
})->skip(fn (): bool => DB::getDriverName() !== 'sqlite', 'The plan of SQLite, which read them all.');
