<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Api\ApiTokens;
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
use App\Support\PublicAddress;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Modules\Absences\Domain\AbsenceRequest;
use Modules\Ai\Domain\AiRequest;
use Modules\Ai\Domain\AiSetting;
use Modules\Ai\Domain\Provider;
use Modules\Ai\Domain\UseCaseSetting;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Expenses\Domain\Expense;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\Invoices;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Quotes\Domain\Quote;
use Modules\Quotes\Domain\Quotes;
use Modules\Rates\Domain\Rates;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timesheets;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueReader;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTypes;

/*
 * S-1723, S-1861 to S-1863: what a person types becomes filled forms, and a
 * person confirms. Only the typed text goes to the provider; names and numbers
 * are matched here, among what the person may see; what is confirmed goes
 * through the action of its module, with its rights and checks.
 */

beforeEach(function () {
    $this->travelTo('2027-02-01 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    $pair = sodium_crypto_sign_keypair();
    config(['license-keys.keys' => [['kid' => 'k', 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)), 'valid_from' => '2026-09-01T00:00:00Z', 'valid_until' => '2027-12-31T00:00:00Z', 'status' => 'active']]]);
    app()->forgetScopedInstances();
    app(InstanceLicense::class)->install(LicenseToken::encode([
        'addons' => [], 'features' => [], 'binding' => ['domains' => ['localhost'], 'instance_id' => app(InstanceId::class)->get()], 'customer' => ['id' => 'lc_1', 'name' => 'Primjer d.o.o.'],
        'edition' => 'business', 'plan' => 'founding_customer_business', 'issued_at' => '2026-09-02T09:00:00Z', 'not_before' => '2026-09-02T00:00:00Z', 'expires_at' => '2027-09-01T00:00:00Z',
        'grace' => ['expiry_days' => 14], 'iss' => 'projektra-licensing', 'kid' => 'k', 'license_id' => 'lic_01JD8QA2H6W4C8E0G2J4L6N8Q0', 'seats' => ['full' => 12, 'light' => 5], 'serial' => 3, 'status' => 'active', 'v' => 1,
    ], sodium_crypto_sign_secretkey($pair)));
    app()->forgetInstance(InstanceLicense::class);
    foreach (['work', 'invoices', 'quotes', 'expenses', 'absences', 'ai', 'command_window'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    app()->forgetScopedInstances();
    $this->app->instance(PublicAddress::class, new class extends PublicAddress
    {
        protected function addresses(string $host): array
        {
            return $host === 'api.example.com' ? ['93.184.215.14'] : [];
        }
    });
    // No test reaches a provider: whatever is not answered here fails.
    Http::preventStrayRequests();
    $this->reply = '{"steps":[]}';
    Http::fake(['api.example.com/*' => fn () => Http::response(['choices' => [['message' => ['content' => $this->reply], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 20]])]);

    $this->admin = cwUser('admin', 'Admina Adminović');
    $this->company = app(Companies::class)->create([
        'company' => ['name' => 'Demo kupac', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE'],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '10000', 'country_code' => 'DE'],
        'contacts' => [['last_name' => 'Billing', 'email' => 'billing@customer.test', 'invoice_recipient' => true]],
    ], $this->admin);
    $this->portal = cwProject('P-00001', 'Portal');
    $this->secret = cwProject('P-00002', 'Skriveno');
});

function cwSeller(): void
{
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], test()->admin);
    app()->forgetScopedInstances();
}

function cwUser(string $role, string $name): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => $name]);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

function cwProject(string $number, string $name): Project
{
    return Project::query()->create(['number' => $number, 'name' => $name, 'company_id' => test()->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
}

function cwMember(Project $project, User $user, string $role = 'project_member'): void
{
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', $role)->firstOrFail()->id]);
    app()->forgetScopedInstances();
}

function cwAiOn(bool $enabled = true, bool $use = true): void
{
    AiSetting::query()->create(['enabled' => $enabled, 'redact' => true]);
    $provider = Provider::query()->create(['name' => 'Model A', 'kind' => 'chat', 'url' => 'https://api.example.com/v1', 'api_key' => 'secret-key', 'key_print' => 'abcd1234', 'model' => 'model-a', 'input_price' => 200, 'output_price' => 800]);
    if ($use) {
        UseCaseSetting::query()->create(['use_case' => 'command_window.command', 'enabled' => true, 'provider_id' => $provider->id, 'categories' => ['commands']]);
    }
}

function cwIssue(Project $project, string $title): Issue
{
    $type = array_find(app(IssueTypes::class)->all(), fn ($t) => $t->standard === 'task')->id;

    return app(Issues::class)->create($project->id, ['title' => $title, 'issue_type_id' => $type], [], test()->admin);
}

/** @param array<array-key, mixed>|string $model one step, a list of steps, or what the provider answers as it is */
function cwAsk(User $user, string $command, array|string $model, array $page = [])
{
    test()->reply = is_string($model) ? $model : (string) json_encode(['steps' => array_is_list($model) ? $model : [$model], 'more' => false]);
    app()->forgetScopedInstances();

    return test()->actingAs($user)->postJson('/command-window/proposal', ['command' => $command, ...($page === [] ? [] : ['page' => $page])]);
}

/** A field of a step of the answer. */
function cwField($answer, string $name, int $step = 0): array
{
    return collect($answer->json("steps.{$step}.fields"))->firstWhere('name', $name) ?? [];
}

/** @return array<string, mixed> what the page sends when the person changes nothing but what is given */
function cwValues($answer, array $changed = [], int $step = 0): array
{
    $values = [];
    foreach ($answer->json("steps.{$step}.fields") as $field) {
        if ($field['value'] !== null) {
            $values[$field['name']] = $field['value'];
        }
    }

    return [...$values, ...$changed];
}

function cwRun(User $user, string $action, array $values)
{
    app()->forgetScopedInstances();

    return test()->actingAs($user)->postJson('/command-window/run', ['action' => $action, 'values' => $values]);
}

function cwPackage(Project $project, string $name): string
{
    $contract = Contract::query()->create(['project_id' => $project->id, 'number' => "SOW-{$project->number}", 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);

    return app(WorkBreakdown::class)->add($project, ['name' => $name, 'billable' => true, 'contract_id' => $contract->id], null)->id;
}

it('is not there until AI is set up for it, and asks nobody', function () {
    $this->withoutVite();
    $shared = fn (bool $there) => $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page->where('commandWindow', $there));
    $off = function () use ($shared): void {
        app()->forgetScopedInstances();
        $this->actingAs($this->admin)->get('/command-window')->assertNotFound();
        $this->postJson('/command-window/proposal', ['command' => 'create a task in Portal: x'])->assertUnprocessable()->assertJsonValidationErrors('ai');
        $shared(false);
    };
    $off();
    cwAiOn(enabled: false);
    $off();
    AiSetting::query()->firstOrFail()->update(['enabled' => true]);
    UseCaseSetting::query()->firstOrFail()->update(['categories' => []]);
    $off();
    Http::assertNothingSent();
    expect(AiRequest::query()->count())->toBe(0);

    UseCaseSetting::query()->firstOrFail()->update(['categories' => ['commands']]);
    app()->forgetScopedInstances();
    $this->actingAs($this->admin)->get('/command-window')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('CommandWindow::CommandWindow', false));
    $shared(true);

    // Without the right to use AI there is nothing either.
    $external = cwUser('external', 'Vanjski Suradnik');
    $this->actingAs($external)->get('/command-window')->assertForbidden();
    $this->postJson('/command-window/proposal', ['command' => 'x'])->assertForbidden();
    Http::assertNothingSent();
});

it('sends only the typed text, proposes a filled task and makes it only when confirmed', function () {
    cwAiOn();
    cwUser('employee', 'Amar Hodžić');
    $command = 'create a task in Portal: check the backup';
    $answer = cwAsk($this->admin, $command, ['action' => 'create_task', 'project' => 'portal', 'title' => 'Check the backup'])->assertOk()
        ->assertJsonPath('outcome', 'proposal')->assertJsonCount(1, 'steps')->assertJsonPath('steps.0.action', 'create_task')->assertJsonPath('steps.0.title', 'Create a task');
    expect(cwField($answer, 'title')['value'])->toBe('Check the backup')->and(cwField($answer, 'project')['value'])->toBe($this->portal->id);
    Http::assertSent(function ($request) use ($command) {
        $input = $request['messages'][1]['content'];

        return str_contains($input, "<data kind=\"commands\">\n{$command}\n</data>") && substr_count($input, '<data ') === 1
            && ! str_contains($request->body(), 'Skriveno') && ! str_contains($request->body(), 'Amar') && ! str_contains($request->body(), 'Demo kupac');
    });
    expect(Issue::query()->count())->toBe(0);

    $done = cwRun($this->admin, 'create_task', cwValues($answer))->assertCreated()->assertJsonPath('text', 'PORT-1 Check the backup');
    expect(Issue::query()->sole()->only(['reporter_id', 'id']))->toBe(['reporter_id' => $this->admin->id, 'id' => $done->json('id')])->and($done->json('url'))->toBe("/tasks/{$done->json('id')}");
    $this->postJson("/ai/requests/{$answer->json('request')}", ['accepted' => true])->assertOk();
    $logged = AiRequest::query()->sole();
    expect($logged->only(['use_case', 'categories', 'status', 'accepted']))->toBe(['use_case' => 'command_window.command', 'categories' => ['commands'], 'status' => 'done', 'accepted' => true]);
});

it('fills a ticket with person, day and priority, and lets the person choose the project (S-1862)', function () {
    cwAiOn();
    $emir = cwUser('employee', 'Emir Radnik');
    cwMember($this->portal, $emir);
    $answer = cwAsk($this->admin, 'ticket for Emir: renew the certificate, due Friday', ['action' => 'create_task', 'project' => null, 'title' => 'Renew the certificate', 'description' => null, 'person' => 'Emir', 'due' => '2027-02-05', 'priority' => 'high']);
    // Two projects: the person chooses, and in each the people that can do it there.
    expect(cwField($answer, 'project'))->toMatchArray(['value' => null, 'required' => true])->and(cwField($answer, 'project')['options'])->toHaveCount(2)
        ->and(cwField($answer, 'assignee_id')['by'])->toBe('project')->and(cwField($answer, 'assignee_id')['options_by'][$this->portal->id])->toBe([['value' => $emir->id, 'text' => 'Emir Radnik']])
        ->and(cwField($answer, 'due_date')['value'])->toBe('2027-02-05')->and(cwField($answer, 'priority')['value'])->toBe('high');
    // The model is told the day, so it can say which Friday.
    Http::assertSent(fn ($request) => str_contains($request->body(), 'Today is 2027-02-01, a Monday'));

    cwRun($this->admin, 'create_task', cwValues($answer, ['project' => $this->portal->id, 'assignee_id' => $emir->id]))->assertCreated();
    $issue = Issue::query()->sole();
    expect($issue->only(['project_id', 'assignee_id', 'priority']))->toBe(['project_id' => $this->portal->id, 'assignee_id' => $emir->id, 'priority' => 'high'])->and($issue->due_date->toDateString())->toBe('2027-02-05');
});

it('means the project of the page it was typed on, and offers the others (S-1861)', function () {
    cwAiOn();
    $issue = cwIssue($this->portal, 'Check the backup');
    $task = ['action' => 'create_task', 'project' => null, 'title' => 'Check the form'];
    foreach ([['project' => $this->portal->id], ['issue' => $issue->id]] as $page) {
        $field = cwField(cwAsk($this->admin, 'create a ticket: check the form', $task, $page), 'project');
        expect($field['value'])->toBe($this->portal->id)->and($field['options'])->toHaveCount(2);
    }
    // A task without a name is the one on the page; a named one is not.
    expect(cwField(cwAsk($this->admin, 'due Friday', ['action' => 'change_task', 'due' => '2027-02-05'], ['issue' => $issue->id]), 'task')['value'])->toBe($issue->id);
    // What the person may not see does not count, and nothing is said about it.
    $lead = cwUser('project_lead', 'Lejla Voditelj');
    cwMember($this->portal, $lead, 'project_lead');
    $hidden = cwIssue($this->secret, 'Hidden');
    cwAsk($lead, 'due Friday', ['action' => 'change_task', 'due' => '2027-02-05'], ['issue' => $hidden->id])->assertJsonPath('outcome', 'no_match');
    expect(cwField(cwAsk($lead, 'x', $task, ['project' => $this->secret->id]), 'project')['options'])->toBe([['value' => $this->portal->id, 'text' => 'P-00001 Portal']]);
    // The page goes to nobody outside.
    Http::assertNotSent(fn ($request) => str_contains($request->body(), $this->portal->id) || str_contains($request->body(), $issue->id));
    $this->actingAs($this->admin)->postJson('/command-window/proposal', ['command' => 'x', 'page' => ['user' => 'x']])->assertUnprocessable();
});

it('asks which person when more than one fits, and changes nothing before', function () {
    cwAiOn();
    $first = cwUser('employee', 'Amar Hodžić');
    $second = cwUser('employee', 'Amar Begić');
    $outsider = cwUser('employee', 'Amar Izvana');
    cwMember($this->portal, $first);
    cwMember($this->portal, $second);
    $issue = cwIssue($this->portal, 'Check the backup');
    $key = 'PORT-1';
    $assign = fn (string $command, ?string $task, string $person) => cwAsk($this->admin, $command, ['action' => 'change_task', 'task' => $task, 'person' => $person]);
    $people = fn ($answer): array => cwField($answer, 'assignee_id')['options_by'][$issue->id];

    $answer = $assign("assign {$key} to Amar", strtolower($key), 'Amar')->assertOk()->assertJsonPath('outcome', 'proposal');
    expect(cwField($answer, 'task')['value'])->toBe($issue->id)->and(cwField($answer, 'assignee_id')['value'])->toBeNull()
        ->and(array_column($people($answer), 'value'))->toEqualCanonicalizing([$first->id, $second->id])->not->toContain($outsider->id)
        ->and($issue->refresh()->assignee_id)->toBeNull();

    cwRun($this->admin, 'change_task', cwValues($answer, ['assignee_id' => $second->id]))->assertCreated();
    expect($issue->refresh()->assignee_id)->toBe($second->id);

    // By words of the title and without diacritics; "@me" is the person who writes.
    expect($people($assign('assign the backup task to Begic', 'backup', 'begic')))->toBe([['value' => $second->id, 'text' => 'Amar Begić']])
        ->and($people($assign('give me PORT-1', $key, '@me')))->toBe([['value' => $this->admin->id, 'text' => 'Admina Adminović']]);
    $assign('assign PORT-1 to Nobody', $key, 'Nobody')->assertJsonPath('outcome', 'no_match')->assertJsonPath('steps', []);
    $assign('assign PORT-9 to Amar', 'PORT-9', 'Amar')->assertJsonPath('outcome', 'no_match');
    $assign('assign that task to Amar', null, 'Amar')->assertJsonPath('outcome', 'no_match');
});

it('changes status, day and priority of a task together or not at all (S-1862)', function () {
    cwAiOn();
    $issue = cwIssue($this->portal, 'Check the backup');
    app()->setLocale('en');
    $steps = app(IssueReader::class)->steps($issue, $this->admin);
    $answer = cwAsk($this->admin, 'PORT-1 moves on, urgent', ['action' => 'change_task', 'task' => 'PORT-1', 'person' => null, 'status' => $steps[0]['to'], 'due' => '2027-02-05', 'priority' => 'highest'])->assertJsonPath('outcome', 'proposal');
    expect(cwField($answer, 'transition')['options_by'][$issue->id])->toBe([['value' => $steps[0]['key'], 'text' => $steps[0]['to']]]);
    $was = $issue->refresh()->status;

    // The step is refused: the day stays as it was, too.
    cwRun($this->admin, 'change_task', cwValues($answer, ['transition' => 'no_such_step']))->assertUnprocessable();
    expect($issue->refresh()->due_date)->toBeNull()->and($issue->status)->toBe($was);
    cwRun($this->admin, 'change_task', cwValues($answer, ['transition' => $steps[0]['key']]))->assertCreated();
    expect($issue->refresh()->status)->not->toBe($was)->and($issue->priority)->toBe('highest')->and($issue->due_date->toDateString())->toBe('2027-02-05');

    // A word that names no status leaves the choice to the person.
    $open = cwField(cwAsk($this->admin, 'PORT-1 is nonsense', ['action' => 'change_task', 'task' => 'PORT-1', 'status' => 'Nonsense']), 'transition');
    expect($open['value'])->toBeNull()->and(count($open['options_by'][$issue->id]))->toBeGreaterThan(1);
    cwAsk($this->admin, 'change PORT-1', ['action' => 'change_task', 'task' => 'PORT-1'])->assertJsonPath('outcome', 'cannot');
});

it('fills a new customer, leaves open what was not said and decides no tax status that does not follow (S-1862)', function () {
    cwAiOn();
    $ask = fn (array $given) => cwAsk($this->admin, 'new customer', ['action' => 'create_company', 'name' => 'Novi d.o.o.', ...$given]);
    $answer = $ask(['country' => 'ba', 'city' => 'Zenica', 'contact' => 'Amra Ana Test', 'email' => 'amra@customer.test']);
    expect(cwField($answer, 'address.line1'))->toMatchArray(['value' => null, 'required' => true])
        // A business or a private person outside the EU: that is for a person to say.
        ->and(cwField($answer, 'tax.tax_status'))->toMatchArray(['value' => null, 'required' => true])
        ->and(cwField($answer, 'contacts.0.last_name')['value'])->toBe('Test')->and(cwField($answer, 'contacts.0.first_name')['value'])->toBe('Amra Ana');
    expect(cwField($ask([]), 'tax.tax_status')['value'])->toBe('domestic')
        ->and(cwField($ask(['country' => 'AT']), 'tax.tax_status')['value'])->toBeNull()
        ->and(cwField($ask(['country' => 'AT', 'vat_id' => 'ATU12345675']), 'tax.tax_status')['value'])->toBe('eu_business')
        ->and(cwField($ask(['country' => 'Bosnia']), 'address.country_code')['value'])->toBeNull();

    // What is refused is named by its field.
    cwRun($this->admin, 'create_company', cwValues($answer))->assertUnprocessable()->assertJsonValidationErrors(['address.line1', 'tax.tax_status']);
    expect(Company::query()->count())->toBe(1);
    $id = cwRun($this->admin, 'create_company', cwValues($answer, ['address.line1' => 'Ulica 1', 'tax.tax_status' => 'non_eu_business']))->assertCreated()->json('id');
    $company = Company::query()->with('contacts')->findOrFail($id);
    expect($company->only(['name', 'kind', 'currency', 'status']))->toBe(['name' => 'Novi d.o.o.', 'kind' => 'customer', 'currency' => 'EUR', 'status' => 'active'])->and($company->contacts->sole()->email_normalized)->toBe('amra@customer.test');
});

it('fills a project for a customer in the currency of the customer (S-1862)', function () {
    cwAiOn();
    $this->company->update(['currency' => 'USD']);
    $answer = cwAsk($this->admin, 'project Website for Demo from March', ['action' => 'create_project', 'name' => 'Website', 'customer' => 'demo', 'start' => '2027-03-01', 'end' => null, 'billing' => 'fixed_price']);
    expect(cwField($answer, 'company_id')['value'])->toBe($this->company->id);
    $id = cwRun($this->admin, 'create_project', cwValues($answer))->assertCreated()->json('id');
    $project = Project::query()->findOrFail($id);
    expect($project->only(['name', 'company_id', 'currency', 'billing_model']))->toBe(['name' => 'Website', 'company_id' => $this->company->id, 'currency' => 'USD', 'billing_model' => 'fixed_price'])->and($project->start_date->toDateString())->toBe('2027-03-01');
});

it('books time on a day, added to what is there (S-1862)', function () {
    cwAiOn();
    $worker = cwUser('employee', 'Emir Radnik');
    cwMember($this->portal, $worker);
    $package = cwPackage($this->portal, 'Consulting');
    cwPackage($this->secret, 'Consulting');
    $answer = cwAsk($worker, 'an hour and a half on Portal yesterday: talks', ['action' => 'book_time', 'project' => 'Portal', 'package' => null, 'day' => '2027-01-31', 'hours' => 1.5, 'description' => 'Talks']);
    expect(cwField($answer, 'work_package_id'))->toMatchArray(['value' => $package])->and(cwField($answer, 'minutes'))->toMatchArray(['value' => '90', 'kind' => 'duration']);
    cwRun($worker, 'book_time', cwValues($answer))->assertCreated()->assertJsonPath('url', '/timesheets?date=2027-01-31');
    cwRun($worker, 'book_time', cwValues($answer))->assertCreated();
    expect(TimeEntry::query()->sole()->only(['duration_minutes', 'user_id', 'status']))->toBe(['duration_minutes' => 180, 'user_id' => $worker->id, 'status' => 'draft']);
    // Only what the person can book on.
    cwAsk($worker, 'x', ['action' => 'book_time', 'project' => 'Skriveno', 'hours' => 1])->assertJsonPath('outcome', 'no_match');
    cwRun($worker, 'book_time', [...cwValues($answer), 'minutes' => '0'])->assertUnprocessable()->assertJsonValidationErrors('minutes');
});

it('enters an expense as it was paid, and one by the rate of the company (S-1862)', function () {
    cwAiOn();
    $worker = cwUser('employee', 'Emir Radnik');
    cwMember($this->portal, $worker);
    cwPackage($this->portal, 'Consulting');
    $answer = cwAsk($worker, 'taxi 25.50 yesterday for Portal', ['action' => 'enter_expense', 'project' => 'Portal', 'kind' => 'transport', 'day' => '2027-01-31', 'amount' => 25.5, 'tax' => null, 'currency' => null, 'quantity' => null, 'description' => 'Taxi']);
    expect(cwField($answer, 'amount')['value'])->toBe('25.5')->and(cwField($answer, 'currency')['value'])->toBe('EUR')->and(cwField($answer, 'quantity'))->toBe([]);
    cwRun($worker, 'enter_expense', cwValues($answer))->assertCreated();
    expect(Expense::query()->sole()->only(['amount_minor', 'currency', 'type', 'status', 'user_id']))->toBe(['amount_minor' => 2550, 'currency' => 'EUR', 'type' => 'transport', 'status' => 'draft', 'user_id' => $worker->id]);
    $drive = cwAsk($worker, '120 km to Portal', ['action' => 'enter_expense', 'project' => 'Portal', 'kind' => 'mileage', 'quantity' => 120, 'description' => 'Drive']);
    expect(cwField($drive, 'quantity')['value'])->toBe('120')->and(cwField($drive, 'amount'))->toBe([]);
});

it('asks for an absence as the page does (S-1862)', function () {
    cwAiOn();
    $worker = cwUser('employee', 'Emir Radnik');
    $answer = cwAsk($worker, 'training on 1 and 2 March', ['action' => 'ask_absence', 'kind' => 'training', 'first' => '2027-03-01', 'last' => '2027-03-02'])->assertJsonPath('steps.0.note', null);
    cwRun($worker, 'ask_absence', cwValues($answer))->assertCreated();
    expect(AbsenceRequest::query()->sole()->only(['user_id', 'type', 'status']))->toBe(['user_id' => $worker->id, 'type' => 'training', 'status' => 'requested']);
    // Hours are not turned into a day without a word where the company has none.
    $hours = cwAsk($worker, 'off on 3 March from 9 to 11', ['action' => 'ask_absence', 'kind' => 'personal', 'first' => '2027-03-03', 'from' => '09:00', 'to' => '11:00']);
    expect($hours->json('steps.0.note'))->toBeString()->and(cwField($hours, 'end_date')['value'])->toBe('2027-03-03');
    cwRun($worker, 'ask_absence', cwValues($hours))->assertUnprocessable();
});

it('drafts an invoice of typed lines in the currency of the customer, and decides no tax by the model (S-1862)', function () {
    cwAiOn();
    cwSeller();
    $answer = cwAsk($this->admin, 'invoice for Demo for 10 hours at 80', ['action' => 'draft_invoice', 'customer' => 'Demo', 'from' => null, 'to' => null, 'lines' => [['description' => 'Consulting', 'quantity' => 10, 'unit' => 'hour', 'price' => 80]]]);
    expect(cwField($answer, 'company_id'))->toMatchArray(['value' => $this->company->id])->and(cwField($answer, 'company_id')['options'][0]['text'])->toEndWith('(EUR)')
        ->and(cwField($answer, 'lines')['value'])->toBe([['description' => 'Consulting', 'quantity' => '10', 'unit' => 'hour', 'price' => '80']])->and(cwField($answer, 'service_from')['value'])->toBe('2027-02-01');
    expect(Invoice::query()->count())->toBe(0);
    $id = cwRun($this->admin, 'draft_invoice', cwValues($answer))->assertCreated()->json('id');
    $invoice = Invoice::query()->findOrFail($id);
    $preview = app(Invoices::class)->preview($invoice);
    expect($invoice->only(['status', 'number', 'currency']))->toBe(['status' => 'draft', 'number' => null, 'currency' => 'EUR'])
        ->and($invoice->lines()->sole()->only(['description', 'unit', 'net_minor']))->toBe(['description' => 'Consulting', 'unit' => 'hour', 'net_minor' => 80000])
        // 19 % on 800.00: the rate of the country, by the rules of the program.
        ->and($preview['totals']?->taxMinor)->toBe(15200);

    // A tax, a number or a due day the model makes up is refused, not dropped in silence.
    cwAsk($this->admin, 'x', ['action' => 'draft_invoice', 'customer' => 'Demo', 'tax_rate' => 0])->assertJsonPath('outcome', 'cannot');
    cwAsk($this->admin, 'x', ['action' => 'draft_invoice', 'customer' => 'Demo', 'lines' => [['description' => 'a', 'quantity' => 1, 'price' => 1, 'rate_class' => 'zero']]])->assertJsonPath('outcome', 'cannot');
    // What was not said is asked for.
    $open = cwAsk($this->admin, 'x', ['action' => 'draft_invoice', 'customer' => 'Demo', 'lines' => [['description' => 'Work', 'quantity' => null, 'unit' => null, 'price' => null]]]);
    cwRun($this->admin, 'draft_invoice', cwValues($open))->assertUnprocessable()->assertJsonValidationErrors(['lines.0.quantity', 'lines.0.unit', 'lines.0.unit_price']);
});

it('drafts a quote with its lines (S-1862)', function () {
    cwAiOn();
    cwSeller();
    $answer = cwAsk($this->admin, 'quote for Demo: website', ['action' => 'draft_quote', 'customer' => 'Demo', 'title' => 'Website', 'lines' => [['description' => 'Design', 'quantity' => 10, 'unit' => 'hour', 'price' => 80], ['description' => 'Setup', 'quantity' => 1, 'unit' => 'flat', 'price' => 99.5]]]);
    // A line that is refused leaves no quote behind.
    $bad = cwValues($answer);
    $bad['lines'][1]['quantity'] = 'many';
    cwRun($this->admin, 'draft_quote', $bad)->assertUnprocessable()->assertJsonValidationErrors('lines.1.quantity');
    expect(Quote::query()->count())->toBe(0);
    $quote = Quote::query()->findOrFail(cwRun($this->admin, 'draft_quote', cwValues($answer))->assertCreated()->json('id'));
    expect($quote->latest()->only(['status', 'net_minor']))->toBe(['status' => 'draft', 'net_minor' => 89950])->and($quote->company_id)->toBe($this->company->id);
});

it('makes an invoice from the time of a month only as a draft', function () {
    cwAiOn();
    cwSeller();
    $package = cwPackage($this->portal, 'Consulting');
    app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', $this->admin);
    $worker = cwUser('employee', 'Emir Radnik');
    cwMember($this->portal, $worker);
    $time = app(Timesheets::class)->book($worker, $package, '2027-01-12', 60, 'Analysis');
    app(Timesheets::class)->submitWeek($worker, '2027-01-12');
    app(Timesheets::class)->approve($this->admin, [$time->id]);

    $ask = fn (array $given) => cwAsk($this->admin, 'invoice for Portal', ['action' => 'invoice_time', 'project' => 'Portal', ...$given]);
    // Without a period the one the invoices page offers: the month before. Half a period stays half.
    $answer = $ask([]);
    expect(cwValues($answer))->toBe(['project_id' => $this->portal->id, 'period_from' => '2027-01-01', 'period_to' => '2027-01-31'])
        ->and(cwValues($ask(['from' => '2026-12-01', 'to' => '2026-12-31'])))->toMatchArray(['period_from' => '2026-12-01', 'period_to' => '2026-12-31'])
        ->and(cwField($ask(['from' => '2027-01-15']), 'period_to')['value'])->toBeNull();
    expect(Invoice::query()->count())->toBe(0);
    cwRun($this->admin, 'invoice_time', [...cwValues($answer), 'period_to' => '2026-12-31'])->assertUnprocessable();

    cwRun($this->admin, 'invoice_time', cwValues($answer))->assertCreated();
    expect(Invoice::query()->sole()->only(['status', 'number']))->toBe(['status' => 'draft', 'number' => null]);
});

it('proposes the invoice of an accepted quote', function () {
    cwAiOn();
    cwSeller();
    $quote = app(Quotes::class)->create($this->company->id, 'New portal', $this->admin);
    app(Quotes::class)->save($quote, ['title' => 'New portal', 'valid_until' => '2027-03-01', 'discount_ppm' => 0, 'intro' => null, 'closing' => null, 'lines' => [['id' => null, 'kind' => 'fixed', 'job_role_id' => null, 'description' => 'Work', 'quantity' => '1', 'unit' => 'flat', 'unit_price' => '100', 'unit_cost' => '60', 'discount_ppm' => 0, 'rate_class' => 'standard', 'choice' => 'included']]], $this->admin, true);
    $ask = fn (string $which) => cwAsk($this->admin, "invoice from quote {$which}", ['action' => 'invoice_quote', 'quote' => $which]);
    $ask($quote->number)->assertJsonPath('outcome', 'no_match');
    app(Quotes::class)->send($quote, [], $this->admin);
    $this->actingAs($this->admin)->post("/quotes/{$quote->id}/decision", ['decision' => 'accept', 'decided_on' => '2027-02-01', 'name' => 'Buyer'])->assertSessionHasNoErrors();

    expect(cwField($ask('demo'), 'quote')['value'])->toBe($quote->id);
    $answer = $ask($quote->number)->assertJsonPath('steps.0.action', 'invoice_quote');
    expect(Invoice::query()->count())->toBe(0);
    cwRun($this->admin, 'invoice_quote', cwValues($answer))->assertCreated();
    expect(Invoice::query()->sole()->status)->toBe('draft');
});

it('proposes several things in the order they are needed, and later ones know the earlier (S-1863)', function () {
    cwAiOn();
    $answer = cwAsk($this->admin, 'new customer Novi, project Website for them, two tickets', [
        ['action' => 'create_company', 'name' => 'Novi d.o.o.', 'country' => 'DE', 'street' => 'Weg 1', 'city' => 'Ort'],
        ['action' => 'create_project', 'name' => 'Website', 'customer' => 'Novi'],
        ['action' => 'create_task', 'project' => 'Website', 'title' => 'Design'],
        ['action' => 'none', 'about' => 'invoices'],
        ['action' => 'create_task', 'project' => null, 'title' => 'Texts', 'person' => '@me'],
    ])->assertJsonPath('outcome', 'proposal')->assertJsonCount(5, 'steps')->assertJsonPath('more', false)
        ->assertJsonPath('steps.3.action', null)->assertJsonPath('link', ['url' => '/invoices', 'text' => 'Invoices']);
    expect(cwField($answer, 'company_id', 1))->toMatchArray(['value' => '@0', 'options' => [['value' => '@0', 'text' => 'Novi d.o.o. (new)']]])
        ->and(cwField($answer, 'project', 2)['value'])->toBe('@1')
        // Said right after it: the new project is meant, and the others can be chosen.
        ->and(cwField($answer, 'project', 4)['value'])->toBe('@1')->and(cwField($answer, 'project', 4)['options'])->toHaveCount(3)
        ->and(cwField($answer, 'assignee_id', 4)['options_by']['@1'])->toBe([['value' => $this->admin->id, 'text' => 'Admina Adminović']]);

    // Until the first is made, the second is refused.
    cwRun($this->admin, 'create_project', cwValues($answer, step: 1))->assertUnprocessable()->assertJsonValidationErrors('company_id');
    $company = cwRun($this->admin, 'create_company', cwValues($answer))->assertCreated()->json('id');
    $project = cwRun($this->admin, 'create_project', cwValues($answer, ['company_id' => $company], 1))->assertCreated()->json('id');
    cwRun($this->admin, 'create_task', cwValues($answer, ['project' => $project], 2))->assertCreated();
    cwRun($this->admin, 'create_task', cwValues($answer, ['project' => $project, 'assignee_id' => $this->admin->id], 4))->assertCreated();
    expect(Issue::query()->where('project_id', $project)->pluck('title')->all())->toEqualCanonicalizing(['Design', 'Texts']);
});

it('takes no more than twenty things at once and says so (S-1863)', function () {
    cwAiOn();
    $steps = array_map(fn (int $n): array => ['action' => 'create_task', 'project' => 'Portal', 'title' => "Task {$n}"], range(1, 23));
    cwAsk($this->admin, 'many', $steps)->assertJsonCount(20, 'steps')->assertJsonPath('more', true);
});

it('says that somebody may not, without showing figures', function (array $model) {
    cwAiOn();
    $worker = cwUser('employee', 'Emir Radnik');
    cwMember($this->portal, $worker);
    cwIssue($this->portal, 'Backup');
    cwAsk($worker, 'do it', $model)->assertOk()->assertJsonPath('outcome', 'not_allowed')->assertJsonPath('steps', []);
    expect(AiRequest::query()->sole()->accepted)->toBeFalse();
    // Nor by asking to carry it out.
    if ($model['action'] !== 'change_task') {
        cwRun($worker, $model['action'], ['project' => $this->portal->id, 'title' => 'x'])->assertForbidden();
    }
})->with([
    'invoice from time' => [['action' => 'invoice_time', 'project' => 'Portal']],
    'invoice from a quote' => [['action' => 'invoice_quote', 'quote' => null]],
    'invoice with lines' => [['action' => 'draft_invoice', 'customer' => 'Demo']],
    'quote' => [['action' => 'draft_quote', 'customer' => 'Demo']],
    'customer' => [['action' => 'create_company', 'name' => 'x']],
    'project' => [['action' => 'create_project', 'name' => 'x']],
    'create a task' => [['action' => 'create_task', 'project' => 'Portal', 'title' => 'x']],
    'assign to somebody' => [['action' => 'change_task', 'task' => 'PORT-1', 'person' => 'Admina']],
]);

it('checks the rights of the person again when a step is carried out', function () {
    cwAiOn();
    $worker = cwUser('employee', 'Emir Radnik');
    cwMember($this->portal, $worker);
    $issue = cwIssue($this->secret, 'Hidden');
    cwRun($worker, 'change_task', ['task' => $issue->id, 'priority' => 'high'])->assertNotFound();
    cwRun($worker, 'change_task', ['task' => $issue->id, 'assignee_id' => $worker->id])->assertNotFound();
    cwRun($this->admin, 'create_task', ['project' => $this->company->id, 'title' => 'x'])->assertNotFound();
    cwRun($this->admin, 'delete_invoices', ['a' => 1])->assertNotFound();
    $lead = cwUser('project_lead', 'Lejla Voditelj');
    cwMember($this->portal, $lead, 'project_lead');
    cwRun($lead, 'create_task', ['project' => $this->secret->id, 'title' => 'x'])->assertNotFound();
    // A module that is switched off has no actions.
    app(TenantModules::class)->disable('expenses');
    cwRun($worker, 'enter_expense', ['project_id' => $this->portal->id])->assertNotFound();
    cwAsk($this->admin, 'taxi', ['action' => 'enter_expense', 'amount' => 5])->assertJsonPath('outcome', 'cannot');
    expect(Issue::query()->count())->toBe(1);
});

it('cannot do anything outside its list', function (string $model) {
    cwAiOn();
    cwIssue($this->portal, 'Backup');
    cwAsk($this->admin, 'delete all invoices', $model)->assertOk()->assertJsonPath('outcome', 'cannot')->assertJsonPath('steps', []);
    expect(AiRequest::query()->sole()->accepted)->toBeFalse()->and(Issue::query()->count())->toBe(1)->and(Invoice::query()->count())->toBe(0);
})->with([
    'nothing' => ['{"steps":[]}'],
    'not possible' => ['{"steps":[{"action":"none"}]}'],
    'no list' => ['{"action":"create_task","project":"Portal","title":"x"}'],
    'unknown action' => ['{"steps":[{"action":"delete_invoices"}]}'],
    'no action' => ['{"steps":[{"project":"Portal"}]}'],
    'not a step' => ['{"steps":["delete everything"]}'],
    'one key too many' => ['{"steps":[{"action":"create_task","project":"Portal","title":"x","assignee":"Amar"}]}'],
    'a list instead of a name' => ['{"steps":[{"action":"create_task","project":["Portal"],"title":"x"}]}'],
    'a title that is too long' => ['{"steps":[{"action":"create_task","project":"Portal","title":"'.str_repeat('a', 256).'"}]}'],
    'no real day' => ['{"steps":[{"action":"invoice_time","project":"Portal","from":"2027-02-30","to":"2027-03-01"}]}'],
    'a price below nothing' => ['{"steps":[{"action":"draft_invoice","customer":"Demo","lines":[{"description":"x","quantity":1,"price":-5}]}]}'],
]);

it('says on which page it is done instead, only to who has that page (S-1862)', function () {
    cwAiOn();
    cwAsk($this->admin, 'send all open invoices', ['action' => 'none', 'about' => 'invoices'])->assertJsonPath('outcome', 'cannot')->assertJsonPath('link', ['url' => '/invoices', 'text' => 'Invoices']);
    cwAsk(cwUser('employee', 'Emir Radnik'), 'send all open invoices', ['action' => 'none', 'about' => 'invoices'])->assertJsonPath('link', null);
    cwAsk($this->admin, 'x', ['action' => 'none', 'about' => 'https://evil.test'])->assertJsonPath('link', null);
});

it('refuses a command that is missing or too long before anything is sent', function () {
    cwAiOn();
    $this->actingAs($this->admin)->postJson('/command-window/proposal', [])->assertUnprocessable();
    $this->postJson('/command-window/proposal', ['command' => str_repeat('a', 2001)])->assertUnprocessable();
    Http::assertNothingSent();
});

it('matches only what the person may see, and asks on several projects', function () {
    cwAiOn();
    $lead = cwUser('project_lead', 'Lejla Voditelj');
    cwMember($this->portal, $lead, 'project_lead');
    cwIssue($this->secret, 'Hidden work');
    $second = cwProject('P-00003', 'Portal mobile');
    $third = cwProject('P-00004', 'Portal web');
    cwMember($second, $lead, 'project_lead');
    cwMember($third, $lead, 'project_lead');
    $task = fn (?string $name) => cwAsk($lead, "task in {$name}: x", ['action' => 'create_task', 'project' => $name, 'title' => 'x']);

    $task('Skriveno')->assertJsonPath('outcome', 'no_match')->assertJsonPath('steps', []);
    cwAsk($lead, 'assign the hidden work to me', ['action' => 'change_task', 'task' => 'hidden', 'person' => '@me'])->assertJsonPath('outcome', 'no_match');
    // The whole name wins over a part of one; a part that fits several asks.
    expect(cwField($task('Portal'), 'project')['options'])->toHaveCount(1);
    $several = cwField($task('Port'), 'project');
    expect(array_column($several['options'], 'value'))->toEqualCanonicalizing([$this->portal->id, $second->id, $third->id])->and($several['value'])->toBeNull();
    // No project named: the person chooses among those they may use.
    expect(cwField($task(null), 'project')['options'])->toHaveCount(3);
});

it('never finds anything of another company', function () {
    cwAiOn();
    $issue = cwIssue($this->portal, 'Backup of ours');
    $other = Tenant::factory()->withDomain('other.test')->create();
    [$stranger] = app(TenantContext::class)->run($other, function () {
        foreach (['work', 'invoices', 'quotes', 'ai', 'command_window'] as $module) {
            app(TenantModules::class)->enable($module);
        }
        app()->forgetScopedInstances();
        cwAiOn();

        return [cwUser('admin', 'Stranac')];
    });
    app()->forgetScopedInstances();
    $as = function (string $path, array $data) use ($other, $stranger) {
        return app(TenantContext::class)->run($other, function () use ($path, $data, $stranger) {
            app()->forgetScopedInstances();

            return $this->actingAs($stranger)->postJson("http://other.test/command-window/{$path}", $data);
        });
    };
    foreach ([
        ['action' => 'create_task', 'project' => 'Portal', 'title' => 'x'],
        ['action' => 'change_task', 'task' => 'PORT-1', 'person' => '@me'],
        ['action' => 'change_task', 'task' => null, 'person' => '@me'],
        ['action' => 'invoice_time', 'project' => 'Portal'],
        ['action' => 'draft_invoice', 'customer' => 'Demo'],
        ['action' => 'draft_quote', 'customer' => null, 'title' => 'x'],
        ['action' => 'create_project', 'customer' => 'Demo', 'name' => 'x'],
    ] as $model) {
        $this->reply = (string) json_encode(['steps' => [$model]]);
        $as('proposal', ['command' => 'x', 'page' => ['project' => $this->portal->id, 'issue' => $issue->id]])->assertOk()->assertJsonPath('outcome', 'no_match')->assertJsonPath('steps', []);
    }
    $as('run', ['action' => 'change_task', 'values' => ['task' => $issue->id, 'priority' => 'high']])->assertNotFound();
    $as('run', ['action' => 'create_task', 'values' => ['project' => $this->portal->id, 'title' => 'x']])->assertNotFound();
    $as('run', ['action' => 'draft_invoice', 'values' => ['company_id' => $this->company->id, 'service_from' => '2027-01-01', 'service_to' => '2027-01-01']])->assertNotFound();
    $as('run', ['action' => 'draft_quote', 'values' => ['company_id' => $this->company->id, 'title' => 'x']])->assertNotFound();
    $as('run', ['action' => 'create_project', 'values' => ['company_id' => $this->company->id, 'name' => 'x', 'billing_model' => 'internal']])->assertUnprocessable();
    expect(Company::query()->count())->toBe(1)->and(Issue::query()->count())->toBe(1);
});

it('answers over the API with its own scope and that of the action', function () {
    cwAiOn();
    $secret = app(ApiTokens::class)->create($this->admin, 't', ['command_window:write', 'ai:write', 'work:read', 'work:write'], 30)['secret'];
    $this->reply = (string) json_encode(['steps' => [['action' => 'create_task', 'project' => 'Portal', 'title' => 'Check']]]);
    app()->forgetScopedInstances();
    $answer = $this->withToken($secret)->postJson('/api/v1/command-window/proposal', ['command' => 'task in Portal: check'])->assertOk()->assertJsonPath('steps.0.fields.0.value', $this->portal->id);
    $this->postJson('/api/v1/command-window/run', ['action' => 'create_task', 'values' => cwValues($answer)])->assertCreated();
    $this->postJson("/api/v1/ai/requests/{$answer->json('request')}", ['accepted' => true])->assertOk();
    // The scopes of invoices are missing.
    $this->postJson('/api/v1/command-window/run', ['action' => 'draft_invoice', 'values' => ['company_id' => $this->company->id, 'service_from' => '2027-01-01', 'service_to' => '2027-01-01']])->assertForbidden();
    expect(AiRequest::query()->sole()->accepted)->toBeTrue()->and(Issue::query()->count())->toBe(1)->and(Invoice::query()->count())->toBe(0);

    auth()->forgetGuards();
    $other = app(ApiTokens::class)->create($this->admin, 'u', ['ai:write', 'work:read', 'work:write'], 30)['secret'];
    $this->withToken($other)->postJson('/api/v1/command-window/proposal', ['command' => 'x'])->assertForbidden();
    $this->withToken($other)->postJson('/api/v1/command-window/run', ['action' => 'create_task', 'values' => ['project' => $this->portal->id, 'title' => 'x']])->assertForbidden();
    Http::assertSentCount(1);
});

// The token's scopes limit what the assistant may look up, as they limit the pages behind it.
it('names no records over the API to a token that may not read them (S-1723)', function () {
    cwAiOn();
    $secret = app(ApiTokens::class)->create($this->admin, 't', ['command_window:write', 'work:read'], 30)['secret'];
    $this->reply = (string) json_encode(['steps' => [['action' => 'create_task', 'project' => null, 'title' => 'Check']]]);
    app()->forgetScopedInstances();

    $this->withToken($secret)->postJson('/api/v1/command-window/proposal', ['command' => 'new task'])->assertOk()
        ->assertJsonPath('outcome', 'not_allowed')->assertJsonPath('steps', []);
});
