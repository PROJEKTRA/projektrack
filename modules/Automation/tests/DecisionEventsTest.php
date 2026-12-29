<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Automation\Happened;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Modules\Absences\Domain\AbsenceRequest;
use Modules\Absences\Domain\Absences;
use Modules\Automation\Domain\Definition;
use Modules\Automation\Domain\Rule;
use Modules\Automation\Domain\Rules;
use Modules\Automation\Domain\Run;
use Modules\Crm\Domain\Companies;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\Invoices;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkPackage;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timesheets;

/*
 * S-1887: rules on every decision about invoices, absences and time.
 */

beforeEach(function () {
    $this->travelTo('2027-03-05 09:00:00');
    $this->tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM', 'timezone' => 'Europe/Sarajevo']);
    foreach (['timesheets', 'absences', 'invoices', 'automation'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    app()->forgetScopedInstances();
    Notification::fake();
    $this->amra = decidedUser('admin', 'Amra');
    $this->selma = decidedUser('controller', 'Selma');
    $this->emir = decidedUser('employee', 'Emir');
    app(Settings::class)->save('invoices', ['legal_name' => 'Demo d.o.o.', 'street' => 'Ulica 1', 'postal_code' => '72270', 'city' => 'Travnik', 'tax_number' => '4200000000009', 'vat_status' => 'registered', 'vat_id' => '200000000009', 'legal_texts_confirmed' => true], $this->amra);
    app()->forgetScopedInstances();
    $this->client = app(Companies::class)->create([
        'company' => ['name' => 'Klijent d.o.o.', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'BAM', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'BA', 'vat_id' => null, 'tax_number' => '4200000000001'],
        'address' => ['line1' => 'Ulica 2', 'city' => 'Zenica', 'postal_code' => '72000', 'country_code' => 'BA'],
    ], $this->amra);
    // What each rule was told, by trigger.
    $this->told = [];
    Event::listen(function (Happened $h): void {
        $this->told[] = $h;
    });
});

function decidedUser(string $role, string $name): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => $name]);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

function decidedRule(string $trigger): Rule
{
    $rule = app(Rules::class)->save(null, 'Rule', null, ['trigger' => $trigger, 'on' => [], 'query' => '', 'conditions' => [], 'steps' => [['do' => 'automation.notify', 'settings' => ['to' => ['owner'], 'text' => 'told']]]], null, test()->amra);
    app(Rules::class)->switch($rule, true, test()->amra);

    return $rule;
}

function decidedRuns(): int
{
    $tenant = app(TenantContext::class)->current();
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--memory' => 4096]);
    app(TenantContext::class)->set($tenant);
    $found = Run::query()->where('status', 'done')->count();
    Run::query()->toBase()->delete();

    return $found;
}

/** @return list<Happened> what was told of a trigger since the last look */
function decidedTold(string $trigger): array
{
    $found = array_values(array_filter(test()->told, fn (Happened $h): bool => $h->trigger === $trigger));
    test()->told = [];

    return $found;
}

function decidedDraft(string $price = '100'): Invoice
{
    return app(Invoices::class)->draft(test()->client->id, '2027-03-01', '2027-03-05', [['description' => 'Work', 'quantity' => '2', 'unit' => 'piece', 'unit_price' => $price, 'rate_class' => 'standard']], test()->amra);
}

it('tells once that time was sent back, with the hours of all entries of the person', function () {
    decidedRule('timesheets.rejected');
    decidedRule('timesheets.approved');
    $ids = [];
    foreach (['P-00001', 'P-00002'] as $number) {
        $project = Project::query()->create(['number' => $number, 'name' => $number, 'company_id' => $this->client->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'BAM']);
        ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $this->emir->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
        $package = WorkPackage::query()->create(['project_id' => $project->id, 'wbs_code' => '1', 'path' => '0001', 'sort_order' => 1, 'name' => 'Build', 'status' => 'open', 'billable' => true]);
        app()->forgetScopedInstances();
        foreach (['2027-03-01' => 90, '2027-03-02' => 120] as $day => $minutes) {
            app(Timesheets::class)->book($this->emir, $package->id, $day, $minutes, 'Work');
        }
        $ids[] = $project->id;
    }
    app(Timesheets::class)->submitWeek($this->emir, '2027-03-01');
    decidedTold('');
    app()->forgetScopedInstances();
    app(Timesheets::class)->reject($this->selma, TimeEntry::query()->pluck('id')->all(), 'Text is missing');
    [$back] = $told = decidedTold('timesheets.rejected');

    expect($told)->toHaveCount(1)
        ->and($back->values)->toMatchArray(['week.person' => 'Emir', 'week.hours' => '7:00'])
        ->and($back->data['hours'])->toBe(420)
        // A project hears of its own hours only.
        ->and($back->in($ids[0])->values['week.hours'])->toBe('3:30')
        ->and($back->actorId)->toBe($this->selma->id)
        ->and((string) json_encode($back->values))->not->toContain('Text is missing')
        ->and(decidedRuns())->toBe(1);

    app(Timesheets::class)->submitWeek($this->emir, '2027-03-01');
    app(Timesheets::class)->approve($this->selma, TimeEntry::query()->pluck('id')->all());
    expect(decidedTold('timesheets.approved'))->toHaveCount(1)->and(decidedRuns())->toBe(1);
    // Nothing left to decide, nothing told.
    app(Timesheets::class)->approve($this->selma, TimeEntry::query()->pluck('id')->all());
    expect(decidedTold('timesheets.approved'))->toBe([]);
});

it('tells that an absence was refused or cancelled without its kind and its reason', function () {
    decidedRule('absences.rejected');
    decidedRule('absences.cancelled');
    $ask = fn (string $day): AbsenceRequest => app(Absences::class)->request($this->emir, ['type' => 'sick', 'start_date' => $day, 'end_date' => $day, 'half_start' => false, 'half_end' => false, 'note' => 'Doctor', 'deputy_id' => null]);
    app(Absences::class)->decide($this->selma, [$ask('2027-03-08')->id], false, 'Too many away');
    [$refused] = $told = decidedTold('absences.rejected');

    expect($told)->toHaveCount(1)
        ->and(array_keys($refused->values))->toBe(['absence.person', 'absence.from', 'absence.to'])
        ->and((string) json_encode($refused->values))->not->toContain('Too many away')->not->toContain('sick')->not->toContain('Doctor')
        // The days it was asked for, although they are free again.
        ->and($refused->data['days'])->toBeGreaterThan(0)
        ->and(decidedRuns())->toBe(1);

    app(Absences::class)->cancel($this->emir, $ask('2027-03-09'), null);
    expect(decidedTold('absences.cancelled'))->toHaveCount(1)->and(decidedRuns())->toBe(1);
    foreach (app(Definition::class)->triggers($this->amra, null) as $trigger) {
        if (str_starts_with($trigger['key'], 'absences.')) {
            expect($trigger['values'])->toBe(['absence.person', 'absence.from', 'absence.to']);
        }
    }
});

it('tells once that a draft was made, by hand, as a copy or from agreed lines', function () {
    decidedRule('invoices.drafted');
    $draft = decidedDraft();
    [$made] = $told = decidedTold('invoices.drafted');
    expect($told)->toHaveCount(1)->and($made->values['invoice.customer'])->toBe('Klijent d.o.o.')->and($made->data['amount'])->toEqual(['minor' => 23_400, 'currency' => 'BAM']);
    app(Invoices::class)->copy($draft, $this->amra);
    app(Invoices::class)->agreedDraft($this->client->id, '2027-03-05', '2027-03-05', 'BAM', [['description' => 'Agreed', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => '50', 'rate_class' => 'standard']], 0, 'Q-1', $this->amra);
    expect(decidedTold('invoices.drafted'))->toHaveCount(2)->and(decidedRuns())->toBe(3);

    // Thrown away with the transaction it was made in: nothing happened.
    try {
        DB::transaction(function (): void {
            decidedDraft();
            throw new RuntimeException('back');
        });
    } catch (RuntimeException) {
    }
    expect(decidedTold('invoices.drafted'))->toBe([]);
});

it('tells the numbers of a cancelled invoice and of its cancellation, and changes nothing issued', function () {
    decidedRule('invoices.cancelled');
    $draft = decidedDraft();
    app(Invoices::class)->setFiscalReference($draft, '4711', null, $this->amra);
    $invoice = app(Invoices::class)->finalizeUnseen($draft->refresh(), $this->amra);
    $sealed = $invoice->refresh()->content_hash;
    $cancellation = app(Invoices::class)->cancel($invoice, $this->amra);
    [$told] = $all = decidedTold('invoices.cancelled');

    expect($all)->toHaveCount(1)
        ->and($told->values['invoice.number'])->toBe($invoice->number)
        ->and($told->values['invoice.cancellation'])->toBe($cancellation->number)
        ->and($invoice->refresh()->content_hash)->toBe($sealed)
        ->and(decidedRuns())->toBe(1);
});

it('offers a template for refused absences and one for open drafts', function () {
    $this->actingAs($this->amra)->get('/automation/new')->assertInertia(fn (AssertableInertia $page) => $page->where('templates', fn ($all): bool => collect($all)->pluck('name')->intersect(['invoices:auto.template.drafts', 'absences:auto.template.rejected'])->count() === 2));
});
