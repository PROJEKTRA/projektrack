<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Tests\Support;

use App\Authorization\RoleManager;
use App\Licensing\InstanceId;
use App\Licensing\InstanceLicense;
use App\Licensing\LicenseToken;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use Laravel\Sanctum\Sanctum;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\Invoices;
use Modules\Projects\Contracts\PurchasedCosts;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackage;
use Modules\Rates\Domain\Rates;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timesheets;

/**
 * The example all stories of E18 use: project "Website" for Demo d.o.o. in BAM on Wednesday, 31.3.2027, one contract
 * by the hour, 200 hours and 20,000.00 of budget, 100.00 an hour for the customer and 40.00 as cost.
 */
final class WebsiteExample
{
    public Company $company;

    public Project $project;

    public Contract $contract;

    public WorkPackage $design;

    public WorkPackage $build;

    public WorkPackage $launch;

    /** Works in the project, without a right to values. */
    public User $emir;

    /** Leads the project. */
    public User $selma;

    /** Sees all values, approves and issues. */
    public User $lejla;

    public function __construct(public readonly Tenant $tenant)
    {
        test()->travelTo('2027-03-31 09:00:00');
        $tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM', 'timezone' => 'Europe/Sarajevo']);
        foreach (['invoices', 'expenses', 'absences'] as $module) {
            app(TenantModules::class)->enable($module);
        }
        $this->lejla = self::person('controller', 'Lejla');
        $this->emir = self::person('employee', 'Emir');
        $this->selma = self::person('project_lead', 'Selma');
        $this->company = $this->customer('Demo d.o.o.');
        $this->project = $this->project('P-00001', 'Website', ['budget_minutes' => 12_000, 'budget_minor' => 2_000_000]);
        $this->contract = $this->contract('C-1', 'time_and_material');
        $this->design = $this->package('Design', 2_400, 160_000, '2027-03-01', '2027-03-12', 100);
        $this->build = $this->package('Build', 6_000, 400_000, '2027-03-15', '2027-04-09', 50);
        $this->launch = $this->package('Launch', 1_200, 80_000, '2027-04-12', '2027-04-14', 0);
        app(Rates::class)->add('tenant', null, '100', 'BAM', '2026-01-01', $this->lejla);
        app(Rates::class)->add('tenant', null, '40', 'BAM', '2026-01-01', $this->lejla, 'cost');
        self::fresh();
    }

    /** 44:00 hours of Design, 60:00 of Build, 4:00 of them not for the customer, and 300.00 bought for Build. */
    public function worked(): self
    {
        foreach (range(1, 5) as $day) {
            $this->time($this->design, "2027-03-0{$day}", 528);
        }
        foreach ([15, 16, 17, 18, 19] as $day) {
            $this->time($this->build, "2027-03-{$day}", 600);
        }
        $this->time($this->build, '2027-03-22', 360);
        $this->time($this->build, '2027-03-23', 240, billable: false);
        self::bought([$this->build->id => ['2027-03-20' => 30_000]]);

        return $this;
    }

    public static function person(string $role, string $name): User
    {
        // The account is older than all time booked in the example.
        $user = User::factory()->withTwoFactor()->create(['name' => $name, 'locale' => 'en', 'created_at' => '2026-01-01 08:00:00']);
        app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

        // Which type of user it is comes with the role.
        return $user->refresh();
    }

    public function customer(string $name, string $currency = 'BAM'): Company
    {
        return app(Companies::class)->create([
            'company' => ['name' => $name, 'kind' => 'customer', 'document_locale' => 'en', 'currency' => $currency, 'payment_days' => 14, 'einvoice_format' => 'pdf'],
            'tax' => ['tax_status' => 'domestic', 'country_code' => 'BA', 'vat_id' => null, 'tax_number' => '4200000000001'],
            'address' => ['line1' => 'Ulica 2', 'city' => 'Travnik', 'postal_code' => '72270', 'country_code' => 'BA'],
        ], $this->lejla);
    }

    /** @param array<string, mixed> $values */
    public function project(string $number, string $name, array $values = [], ?Company $company = null): Project
    {
        $project = Project::query()->create(['number' => $number, 'name' => $name, 'company_id' => ($company ?? $this->company)->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'BAM', ...$values]);
        self::member($project, $this->emir, 'project_member');
        self::member($project, $this->selma, 'project_lead');

        return $project->refresh();
    }

    public static function member(Project $project, User $user, string $role = 'project_member'): void
    {
        ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', $role)->firstOrFail()->id]);
        self::fresh();
    }

    /** @param array<string, mixed> $values */
    public function contract(string $number, string $type, array $values = [], ?Project $project = null): Contract
    {
        return Contract::query()->create(['project_id' => ($project ?? $this->project)->id, 'number' => $number, 'contract_type' => $type, 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0, ...$values]);
    }

    public function package(string $name, ?int $minutes = null, ?int $cost = null, ?string $from = null, ?string $to = null, int $percent = 0, ?Contract $contract = null, ?Project $project = null, ?WorkPackage $parent = null): WorkPackage
    {
        $package = app(WorkBreakdown::class)->add($project ?? $this->project, ['name' => $name, 'billable' => true, 'contract_id' => $project === null ? ($contract ?? $this->contract)->id : $contract?->id, 'planned_minutes' => $minutes, 'start_date' => $from, 'end_date' => $to], $parent?->id);
        $package->forceFill(['planned_cost_minor' => $cost, 'percent_complete' => $percent])->save();

        return $package->refresh();
    }

    /** Approved time, valued at the rate of its day. */
    public function time(WorkPackage $package, string $date, int $minutes, ?User $person = null, bool $billable = true): TimeEntry
    {
        $entry = $this->open($package, $date, $minutes, $person);
        // The rule of the day is frozen with its approval.
        $package->update(['billable' => $billable]);
        app(Timesheets::class)->approve($this->lejla, [$entry->id]);
        $package->update(['billable' => true]);

        return $entry->refresh();
    }

    /** Time that was handed in and not approved. */
    public function open(WorkPackage $package, string $date, int $minutes, ?User $person = null): TimeEntry
    {
        return TimeEntry::query()->create(['user_id' => ($person ?? $this->emir)->id, 'project_id' => $package->project_id, 'work_package_id' => $package->id, 'contract_id' => $package->contract_id, 'work_date' => $date, 'duration_minutes' => $minutes, 'billable_minutes' => $minutes, 'status' => 'submitted', 'submitted_at' => now()]);
    }

    /**
     * An issued invoice over a flat price, on a contract of the project.
     *
     * @param  array<string, string|null>  $values
     */
    public function invoice(string $price, ?Contract $contract, string $date = '2027-03-31', array $values = []): Invoice
    {
        if (app(Settings::class)->get('invoices.legal_name') !== 'Demo d.o.o. Prodavac') {
            app(Settings::class)->save('invoices', ['legal_name' => 'Demo d.o.o. Prodavac', 'street' => 'Ulica 1', 'postal_code' => '72270', 'city' => 'Travnik', 'tax_number' => '4200000000000', 'vat_id' => '200000000000', 'vat_status' => 'registered', 'bank' => 'Demo banka', 'iban' => 'BA391290079401028494', 'contact' => 'billing@example.test', 'legal_texts_confirmed' => true], self::person('admin', 'Amra'));
            self::fresh();
        }
        test()->travelTo("{$date} 09:00:00");
        $draft = app(Invoices::class)->draft($this->company->id, $date, $date, [['description' => 'Milestone', 'quantity' => '1', 'unit' => 'flat', 'unit_price' => $price, 'rate_class' => 'standard']], $this->lejla);
        $draft->update(['project_id' => $this->project->id, 'contract_number' => $contract?->number, 'fiscal_reference' => 'FR-TEST-1', ...$values]);
        $issued = app(Invoices::class)->finalizeUnseen($draft, $this->lejla);
        test()->travelTo('2027-03-31 09:00:00');

        return $issued;
    }

    /** @param array<string, array<string, int>> $minor by work package and day */
    public static function bought(array $minor): void
    {
        app()->instance(PurchasedCosts::class, new class($minor) implements PurchasedCosts
        {
            /** @param array<string, array<string, int>> $minor */
            public function __construct(private array $minor) {}

            public function byWorkPackage(string|array $projectIds, string $currency, ?string $from = null, ?string $to = null): array
            {
                return array_map(fn (array $days): int => array_sum(array_filter($days, fn (string $day): bool => $day >= ($from ?? '') && $day <= ($to ?? '9999'), ARRAY_FILTER_USE_KEY)), $this->minor);
            }

            public function exist(string $projectId): bool
            {
                return $this->minor !== [];
            }
        });
    }

    /**
     * From now on the test asks the API with a token of this person.
     *
     * @param  list<string>  $scopes
     */
    public static function api(User $user, array $scopes): void
    {
        foreach ($user->roles()->get() as $role) {
            app(RoleManager::class)->grant($role, ['core.api_tokens.manage']);
        }
        self::fresh();
        Sanctum::actingAs($user->refresh(), $scopes);
    }

    /** Forgets what a request keeps, as between two requests. */
    public static function fresh(): void
    {
        app()->forgetScopedInstances();
    }

    /** A valid license of the Business edition for this installation; bind an InstanceId of the test before. */
    public static function business(): void
    {
        $pair = sodium_crypto_sign_keypair();
        config(['license-keys.keys' => [['kid' => 'k', 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)), 'valid_from' => '2026-09-01T00:00:00Z', 'valid_until' => '2027-12-31T00:00:00Z', 'status' => 'active']]]);
        // The one made before does not know this key.
        app()->forgetScopedInstances();
        app(InstanceLicense::class)->install(LicenseToken::encode([
            'addons' => [], 'features' => [], 'binding' => ['domains' => ['localhost'], 'instance_id' => app(InstanceId::class)->get()], 'customer' => ['id' => 'lc_1', 'name' => 'Primjer d.o.o.'],
            'edition' => 'business', 'plan' => 'founding_customer_business', 'issued_at' => '2026-09-02T09:00:00Z', 'not_before' => '2026-09-02T00:00:00Z', 'expires_at' => '2027-09-01T00:00:00Z',
            'grace' => ['expiry_days' => 14], 'iss' => 'projektra-licensing', 'kid' => 'k', 'license_id' => 'lic_01JD8QA2H6W4C8E0G2J4L6N8Q0', 'seats' => ['full' => 12, 'light' => 5], 'serial' => 3, 'status' => 'active', 'v' => 1,
        ], sodium_crypto_sign_secretkey($pair)));
        app()->forgetInstance(InstanceLicense::class);
    }
}
