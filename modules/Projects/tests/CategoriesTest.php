<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\CountryChanging;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Crm\Domain\Companies;
use Modules\Invoices\Domain\InvoiceLine;
use Modules\Invoices\Domain\Invoices;
use Modules\Projects\Contracts\ServiceCategories;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\ServiceCategory;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackage;
use Modules\Rates\Domain\Rates;
use Modules\ServiceReports\Domain\Reports;
use Modules\Timesheets\Domain\Timesheets;

/*
 * S-1829: service categories in the words of the company, each with its tax class.
 */

beforeEach(function () {
    $this->travelTo('2026-11-20 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    foreach (['invoices', 'service_reports'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    app()->forgetScopedInstances();
    $this->admin = catUser('admin');
    $this->controller = catUser('controller');
    $this->employee = catUser('employee');
    $this->company = app(Companies::class)->create([
        'company' => ['name' => 'Customer DE', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '1000', 'country_code' => 'DE'],
    ], $this->controller);
    $this->project = Project::query()->create(['number' => 'P-00001', 'name' => 'GG', 'company_id' => $this->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $this->employee->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    app(Rates::class)->add('tenant', null, '100.00', 'EUR', '2026-01-01', $this->controller);
});

function catUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

/** @return list<array<string, mixed>> the list as the page has it */
function catList(): array
{
    return array_map(fn (array $c): array => array_diff_key($c, ['text' => 0]), test()->actingAs(test()->admin)->get('/projects/categories')->assertOk()->inertiaProps('categories'));
}

/** @param list<array<string, mixed>> $list */
function catSave(array $list): TestResponse
{
    return test()->actingAs(test()->admin)->from('/projects/categories')->put('/projects/categories', ['categories' => $list]);
}

function catPackage(string $name, ?string $category): WorkPackage
{
    $package = app(WorkBreakdown::class)->add(test()->project, ['name' => $name, 'billable' => true], null);
    $package->update(['service_category' => $category]);

    return $package;
}

function catBook(WorkPackage $package, string $date, int $minutes): void
{
    $entry = app(Timesheets::class)->book(test()->employee, $package->id, $date, $minutes, 'Work') ?? throw new LogicException('Not booked.');
    app(Timesheets::class)->submitWeek(test()->employee, $date);
    app(Timesheets::class)->approve(test()->controller, [$entry->id]);
}

/** "Translation" with the reduced class; its key. */
function catTranslation(): string
{
    catSave([...catList(), ['name' => 'Translation', 'rate_class' => 'reduced']])->assertSessionHasNoErrors()->assertRedirect();

    return ServiceCategory::query()->where('name', 'Translation')->sole()->key;
}

it('offers the categories of the company in its order, and keeps a hidden one where it is used', function () {
    $list = catList();
    expect(array_column($list, 'key'))->toBe(WorkPackage::CATEGORIES)->and(array_unique(array_column($list, 'rate_class')))->toBe(['standard']);
    $used = catPackage('Run', 'operations');
    $by = array_column($list, null, 'key');
    $by['support']['name'] = 'Help desk';
    $by['support']['names'] = ['bs' => 'Pomoć'];
    $by['operations']['hidden'] = true;
    catSave([['name' => 'Training'], ...array_values($by)])->assertSessionHasNoErrors()->assertRedirect('/projects/categories');

    $training = ServiceCategory::query()->where('name', 'Training')->sole()->key;
    $options = $this->get("/projects/{$this->project->id}")->assertOk()->inertiaProps('categories');
    expect($options[0])->toBe(['value' => $training, 'text' => 'Training', 'hidden' => false])->and(array_column($options, 'hidden', 'value')['operations'])->toBeTrue()
        ->and(app(ServiceCategories::class)->name('support', 'bs'))->toBe('Pomoć')->and(app(ServiceCategories::class)->name('support', 'en'))->toBe('Help desk')->and(app(ServiceCategories::class)->name('consulting', 'bs'))->toBe('Savjetovanje');
    $this->get("/projects/{$this->project->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('project.work_packages.0.category_name', 'Operations')->etc());

    // The package keeps the hidden one; another one cannot take it.
    $save = fn (WorkPackage $p, string $key) => $this->from('/')->put("/projects/{$this->project->id}/work-packages/{$p->id}", ['name' => $p->name, 'billable' => true, 'service_category' => $key]);
    $save($used, 'operations')->assertSessionHasNoErrors()->assertRedirect();
    $other = catPackage('Teach', null);
    $save($other, 'operations')->assertSessionHasErrors('service_category');
    $save($other, $training)->assertSessionHasNoErrors()->assertRedirect();
    expect(AuditEntry::query()->where('action', 'projects.categories.changed')->sole()->contextData()['changed'])->toEqualCanonicalizing([$training, 'support', 'operations']);
});

it('deletes only a category of the company that nothing uses', function () {
    catSave([...catList(), ['name' => 'Training'], ['name' => 'Travel']])->assertSessionHasNoErrors();
    $keys = ServiceCategory::query()->whereIn('name', ['Training', 'Travel'])->pluck('key', 'name');
    catPackage('Teach', $keys['Training']);
    $without = fn (string $key): array => array_values(array_filter(catList(), fn (array $c): bool => $c['key'] !== $key));
    catSave($without($keys['Training']))->assertSessionHasErrors(['categories' => __('projects:categories.in_use', ['names' => 'Training'])]);
    catSave($without('daily'))->assertSessionHasErrors('categories');
    catSave($without($keys['Travel']))->assertSessionHasNoErrors();
    expect(ServiceCategory::query()->where('key', $keys['Travel'])->exists())->toBeFalse()->and(ServiceCategory::query()->where('key', $keys['Training'])->exists())->toBeTrue();
});

it('refuses two of one name in a language, one without a name and one nobody knows', function () {
    $list = catList();
    catSave([...$list, ['name' => 'consulting']])->assertSessionHasErrors(['categories' => __('projects:categories.same_name', ['name' => 'consulting'])]);
    catSave([...$list, ['name' => 'Coaching', 'names' => ['bs' => 'Savjetovanje']]])->assertSessionHasErrors('categories');
    catSave([...$list, ['name' => ' ']])->assertSessionHasErrors('categories.6.name');
    catSave([...$list, ['key' => 'nobody', 'name' => 'X']])->assertSessionHasErrors('categories.6.key');
    catSave([...$list, ['name' => 'Exempt', 'rate_class' => 'exempt']])->assertSessionHasErrors('categories.6.rate_class');
    expect(ServiceCategory::query()->count())->toBe(0);
    $this->actingAs($this->controller)->put('/projects/categories', ['categories' => $list])->assertForbidden();
});

it('gives the lines of an invoice the tax class of their category', function () {
    $translation = catTranslation();
    catBook(catPackage('Advice', 'consulting'), '2026-11-03', 600);
    catBook(catPackage('Texts', $translation), '2026-11-04', 300);
    $invoice = app(Invoices::class)->draftFromTime($this->project->id, '2026-11-01', '2026-11-30', $this->controller);
    expect($invoice->lines()->get()->map(fn (InvoiceLine $l): array => [$l->net_minor, $l->rate_class])->all())->toBe([[100_000, 'standard'], [50_000, 'reduced']]);
    $totals = app(Invoices::class)->preview($invoice)['totals'];
    expect($totals?->taxMinor)->toBe(22_500)->and(array_column($totals->groups, 'rate_ppm'))->toEqualCanonicalizing([190_000, 70_000]);
    $this->actingAs($this->controller)->get("/invoices/{$invoice->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('invoice.warnings', fn ($w): bool => collect($w)->contains(__('invoices:warning.category_class')))->etc());
});

it('takes the class as it is when the draft is made', function () {
    $translation = catTranslation();
    catBook(catPackage('Texts', $translation), '2026-11-04', 300);
    $list = catList();
    $list[6]['rate_class'] = 'standard';
    catSave($list)->assertSessionHasNoErrors();
    expect(app(Invoices::class)->draftFromTime($this->project->id, '2026-11-01', '2026-11-30', $this->controller)->lines()->sole()->rate_class)->toBe('standard');
});

it('gives an invoice from a report the same classes, never two in one line, and the total of the report', function (string $by, int $lines) {
    $translation = catTranslation();
    $free = catPackage('Texts', $translation);
    catBook(catPackage('Advice', 'consulting'), '2026-11-03', 600);
    catBook($free, '2026-11-04', 300);
    $report = app(Reports::class)->generate($this->project->id, '2026-11-01', '2026-11-30', true, $this->controller);
    expect($report->content()['totals']['category'])->toEqual(['Consulting' => 600, 'Translation' => 300]);
    app(Reports::class)->approve($report, $this->controller);
    // The report keeps the name it was made with.
    $list = catList();
    $list[6]['name'] = 'Languages';
    catSave($list)->assertSessionHasNoErrors();
    expect($report->refresh()->content()['totals']['category'])->toEqual(['Consulting' => 600, 'Translation' => 300]);

    $invoice = app(Invoices::class)->draftFromReport($report->id, $by, $this->controller);
    expect($invoice->lines()->count())->toBe($lines)->and($invoice->lines()->orderBy('net_minor')->pluck('rate_class', 'net_minor')->all())->toBe([50_000 => 'reduced', 100_000 => 'standard'])
        ->and($invoice->refresh()->net_minor)->toBe($report->content()['amounts']['EUR']);
})->with([['package', 2], ['role', 2]]);

it('offers only the classes of the country, and asks before the company moves to one that does not know them', function () {
    catTranslation();
    expect(fn () => event(new CountryChanging('BA', [], $this->admin)))->toThrow(ValidationException::class);
    event(new CountryChanging('AT', [], $this->admin));
    ServiceCategory::query()->delete();
    app()->forgetScopedInstances();
    $this->tenant->update(['country_code' => 'BA']);
    $this->actingAs($this->admin)->get('/projects/categories')->assertInertia(fn (AssertableInertia $p) => $p->component('Projects::Categories', false)->where('classes', ['standard'])->etc());
    catSave([...catList(), ['name' => 'Translation', 'rate_class' => 'reduced']])->assertSessionHasErrors('categories.6.rate_class');
});

it('reads and replaces the list through the API', function () {
    Sanctum::actingAs($this->admin->fresh(), ['projects:read']);
    $list = $this->getJson('/api/v1/projects/categories')->assertOk()->json('categories');
    expect(array_column($list, 'key'))->toBe(WorkPackage::CATEGORIES);
    $this->putJson('/api/v1/projects/categories', ['categories' => $list])->assertForbidden();
    Sanctum::actingAs($this->admin->fresh(), ['projects:read', 'core:admin']);
    $this->putJson('/api/v1/projects/categories', ['categories' => [['name' => 'Training', 'rate_class' => 'reduced'], ...$list]])->assertOk()->assertJsonPath('categories.0.name', 'Training')->assertJsonPath('categories.0.rate_class', 'reduced');
});
