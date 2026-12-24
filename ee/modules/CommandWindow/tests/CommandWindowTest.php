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
use Modules\Ai\Domain\AiRequest;
use Modules\Ai\Domain\AiSetting;
use Modules\Ai\Domain\Provider;
use Modules\Ai\Domain\UseCaseSetting;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Invoices\Domain\Invoice;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Quotes\Domain\Quotes;
use Modules\Rates\Domain\Rates;
use Modules\Timesheets\Domain\Timesheets;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTypes;

/*
 * S-1723: one command, one proposal, a person confirms. Only the typed text
 * goes to the provider; names and numbers are matched here, among what the
 * person may see; nothing changes before the existing action is confirmed.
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
    foreach (['work', 'invoices', 'quotes', 'ai', 'command_window'] as $module) {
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
    $this->reply = '{"action":"none"}';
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

/** @param array<string, mixed>|string $model what the provider answers */
function cwAsk(User $user, string $command, array|string $model)
{
    test()->reply = is_string($model) ? $model : (string) json_encode($model);
    app()->forgetScopedInstances();

    return test()->actingAs($user)->postJson('/command-window/proposal', ['command' => $command]);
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
        ->assertJsonPath('outcome', 'proposal')->assertJsonPath('action', 'create_task')->assertJsonPath('title', 'Check the backup')
        ->assertJsonCount(1, 'options')->assertJsonPath('options.0.value', $this->portal->id);
    Http::assertSent(function ($request) use ($command) {
        $input = $request['messages'][1]['content'];

        return str_contains($input, "<data kind=\"commands\">\n{$command}\n</data>") && substr_count($input, '<data ') === 1
            && ! str_contains($request->body(), 'Skriveno') && ! str_contains($request->body(), 'Amar') && ! str_contains($request->body(), 'Demo kupac');
    });
    expect(Issue::query()->count())->toBe(0);

    // What the page does on Confirm: the action of the tasks, with its own checks.
    $this->post("/tasks/projects/{$this->portal->id}", ['title' => $answer->json('title'), 'issue_type_id' => $answer->json('options.0.type'), 'open' => true])->assertSessionHasNoErrors();
    expect(Issue::query()->sole()->reporter_id)->toBe($this->admin->id);
    $this->postJson("/ai/requests/{$answer->json('request')}", ['accepted' => true])->assertOk();
    $logged = AiRequest::query()->sole();
    expect($logged->only(['use_case', 'categories', 'status', 'accepted']))->toBe(['use_case' => 'command_window.command', 'categories' => ['commands'], 'status' => 'done', 'accepted' => true]);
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

    $answer = cwAsk($this->admin, "assign {$key} to Amar", ['action' => 'assign_task', 'task' => strtolower($key), 'person' => 'Amar'])->assertOk()
        ->assertJsonPath('outcome', 'proposal')->assertJsonCount(1, 'options')->assertJsonPath('options.0.value', $issue->id)->assertJsonCount(2, 'options.0.people');
    expect(array_column($answer->json('options.0.people'), 'value'))->toEqualCanonicalizing([$first->id, $second->id])->not->toContain($outsider->id)
        ->and($issue->refresh()->assignee_id)->toBeNull();

    $this->patch("/tasks/{$issue->id}", ['assignee_id' => $second->id])->assertSessionHasNoErrors();
    expect($issue->refresh()->assignee_id)->toBe($second->id);

    // By words of the title and without diacritics; "@me" is the person who writes.
    cwAsk($this->admin, 'assign the backup task to Begic', ['action' => 'assign_task', 'task' => 'backup', 'person' => 'begic'])
        ->assertJsonPath('options.0.people', [['value' => $second->id, 'text' => 'Amar Begić']]);
    cwAsk($this->admin, 'give me PORT-1', ['action' => 'assign_task', 'task' => $key, 'person' => '@me'])
        ->assertJsonPath('options.0.people', [['value' => $this->admin->id, 'text' => 'Admina Adminović']]);
    cwAsk($this->admin, 'assign PORT-1 to Nobody', ['action' => 'assign_task', 'task' => $key, 'person' => 'Nobody'])
        ->assertJsonPath('outcome', 'no_match')->assertJsonPath('options', []);
    cwAsk($this->admin, 'assign PORT-9 to Amar', ['action' => 'assign_task', 'task' => 'PORT-9', 'person' => 'Amar'])->assertJsonPath('outcome', 'no_match');
    cwAsk($this->admin, 'assign that task to Amar', ['action' => 'assign_task', 'task' => null, 'person' => 'Amar'])->assertJsonPath('outcome', 'no_match');
});

it('makes an invoice from the time of a month only as a draft', function () {
    cwAiOn();
    cwSeller();
    $contract = Contract::query()->create(['project_id' => $this->portal->id, 'number' => 'SOW-1', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    $package = app(WorkBreakdown::class)->add($this->portal, ['name' => 'Consulting', 'billable' => true, 'contract_id' => $contract->id], null);
    app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', $this->admin);
    $worker = cwUser('employee', 'Emir Radnik');
    cwMember($this->portal, $worker);
    $time = app(Timesheets::class)->book($worker, $package->id, '2027-01-12', 60, 'Analysis');
    app(Timesheets::class)->submitWeek($worker, '2027-01-12');
    app(Timesheets::class)->approve($this->admin, [$time->id]);

    $period = ['from' => '2027-01-01', 'to' => '2027-01-31'];
    cwAsk($this->admin, 'make an invoice for Portal for January 2027', ['action' => 'invoice_time', 'project' => 'Portal', ...$period])
        ->assertJsonPath('outcome', 'proposal')->assertJsonPath('options.0.value', $this->portal->id)->assertJsonPath('from', '2027-01-01')->assertJsonPath('to', '2027-01-31');
    // Without a period the one the invoices page offers: the month before.
    cwAsk($this->admin, 'invoice for Portal', ['action' => 'invoice_time', 'project' => 'P-00001'])->assertJsonPath('from', '2027-01-01')->assertJsonPath('to', '2027-01-31');
    expect(Invoice::query()->count())->toBe(0);

    $this->post('/invoices/from-time', ['project_id' => $this->portal->id, 'period_from' => '2027-01-01', 'period_to' => '2027-01-31'])->assertSessionHasNoErrors();
    expect(Invoice::query()->sole()->only(['status', 'number']))->toBe(['status' => 'draft', 'number' => null]);
});

it('proposes the invoice of an accepted quote', function () {
    cwAiOn();
    cwSeller();
    $quote = app(Quotes::class)->create($this->company->id, 'New portal', $this->admin);
    app(Quotes::class)->save($quote, ['title' => 'New portal', 'valid_until' => '2027-03-01', 'discount_ppm' => 0, 'intro' => null, 'closing' => null, 'lines' => [['id' => null, 'kind' => 'fixed', 'job_role_id' => null, 'description' => 'Work', 'quantity' => '1', 'unit' => 'flat', 'unit_price' => '100', 'unit_cost' => '60', 'discount_ppm' => 0, 'rate_class' => 'standard', 'choice' => 'included']]], $this->admin, true);
    cwAsk($this->admin, "invoice from quote {$quote->number}", ['action' => 'invoice_quote', 'quote' => $quote->number])->assertJsonPath('outcome', 'no_match');
    app(Quotes::class)->send($quote, [], $this->admin);
    $this->actingAs($this->admin)->post("/quotes/{$quote->id}/decision", ['decision' => 'accept', 'decided_on' => '2027-02-01', 'name' => 'Buyer'])->assertSessionHasNoErrors();

    cwAsk($this->admin, "invoice from quote {$quote->number}", ['action' => 'invoice_quote', 'quote' => $quote->number])
        ->assertJsonPath('outcome', 'proposal')->assertJsonPath('action', 'invoice_quote')->assertJsonPath('options.0.value', $quote->id);
    cwAsk($this->admin, 'invoice for the quote of Demo', ['action' => 'invoice_quote', 'quote' => 'demo'])->assertJsonPath('options.0.value', $quote->id);
    expect(Invoice::query()->count())->toBe(0);
});

it('says that somebody may not, without showing figures', function (array $model) {
    cwAiOn();
    $worker = cwUser('employee', 'Emir Radnik');
    cwMember($this->portal, $worker);
    cwIssue($this->portal, 'Backup');
    cwAsk($worker, 'do it', $model)->assertOk()->assertJsonPath('outcome', 'not_allowed')->assertJsonPath('options', [])->assertJsonPath('from', null)->assertJsonPath('action', null);
    expect(AiRequest::query()->sole()->accepted)->toBeFalse();
})->with([
    'invoice from time' => [['action' => 'invoice_time', 'project' => 'Portal']],
    'invoice from a quote' => [['action' => 'invoice_quote', 'quote' => null]],
    'create a task' => [['action' => 'create_task', 'project' => 'Portal', 'title' => 'x']],
    'assign to somebody' => [['action' => 'assign_task', 'task' => 'PORT-1', 'person' => 'Admina']],
]);

it('cannot do anything outside its list', function (string $model) {
    cwAiOn();
    cwIssue($this->portal, 'Backup');
    cwAsk($this->admin, 'delete all invoices', $model)->assertOk()->assertJsonPath('outcome', 'cannot')->assertJsonPath('action', null)->assertJsonPath('options', []);
    expect(AiRequest::query()->sole()->accepted)->toBeFalse()->and(Issue::query()->count())->toBe(1)->and(Invoice::query()->count())->toBe(0);
})->with([
    'not possible' => ['{"action":"none"}'],
    'unknown action' => ['{"action":"delete_invoices"}'],
    'no action' => ['{"project":"Portal"}'],
    'one key too many' => ['{"action":"create_task","project":"Portal","title":"x","assignee":"Amar"}'],
    'a list instead of a name' => ['{"action":"create_task","project":["Portal"],"title":"x"}'],
    'a task without a title' => ['{"action":"create_task","project":"Portal","title":"  "}'],
    'a title that is too long' => ['{"action":"create_task","project":"Portal","title":"'.str_repeat('a', 256).'"}'],
    'no real day' => ['{"action":"invoice_time","project":"Portal","from":"2027-02-30","to":"2027-03-01"}'],
    'half a period' => ['{"action":"invoice_time","project":"Portal","from":"2027-01-01","to":null}'],
    'a period backwards' => ['{"action":"invoice_time","project":"Portal","from":"2027-02-01","to":"2027-01-01"}'],
]);

it('refuses a command that is missing or too long before anything is sent', function () {
    cwAiOn();
    $this->actingAs($this->admin)->postJson('/command-window/proposal', [])->assertUnprocessable();
    $this->postJson('/command-window/proposal', ['command' => str_repeat('a', 501)])->assertUnprocessable();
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
    $task = fn (string $name) => cwAsk($lead, "task in {$name}: x", ['action' => 'create_task', 'project' => $name, 'title' => 'x']);

    $task('Skriveno')->assertJsonPath('outcome', 'no_match')->assertJsonPath('options', []);
    cwAsk($lead, 'assign the hidden work to me', ['action' => 'assign_task', 'task' => 'hidden', 'person' => '@me'])->assertJsonPath('outcome', 'no_match');
    // The whole name wins over a part of one; a part that fits several asks.
    $task('Portal')->assertJsonCount(1, 'options');
    expect(array_column($task('Port')->json('options'), 'value'))->toEqualCanonicalizing([$this->portal->id, $second->id, $third->id]);
    // No project named: the person chooses among those they may use.
    cwAsk($lead, 'new task x', ['action' => 'create_task', 'project' => null, 'title' => 'x'])->assertJsonCount(3, 'options');
});

it('never finds anything of another company', function () {
    cwAiOn();
    cwIssue($this->portal, 'Backup of ours');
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
    foreach ([
        ['action' => 'create_task', 'project' => 'Portal', 'title' => 'x'],
        ['action' => 'assign_task', 'task' => 'PORT-1', 'person' => '@me'],
        ['action' => 'assign_task', 'task' => 'Backup', 'person' => '@me'],
        ['action' => 'invoice_time', 'project' => 'Portal'],
    ] as $model) {
        app(TenantContext::class)->run($other, function () use ($stranger, $model): void {
            $this->reply = (string) json_encode($model);
            app()->forgetScopedInstances();
            $this->actingAs($stranger)->postJson('http://other.test/command-window/proposal', ['command' => 'x'])->assertOk()->assertJsonPath('outcome', 'no_match')->assertJsonPath('options', []);
        });
    }
    expect(Company::query()->count())->toBe(1);
});

it('answers over the API with its own scope', function () {
    cwAiOn();
    $secret = app(ApiTokens::class)->create($this->admin, 't', ['command_window:write', 'ai:write', 'work:read'], 30)['secret'];
    $this->reply = (string) json_encode(['action' => 'create_task', 'project' => 'Portal', 'title' => 'Check']);
    app()->forgetScopedInstances();
    $request = $this->withToken($secret)->postJson('/api/v1/command-window/proposal', ['command' => 'task in Portal: check'])->assertOk()->assertJsonPath('options.0.value', $this->portal->id)->json('request');
    $this->postJson("/api/v1/ai/requests/{$request}", ['accepted' => false])->assertOk();
    expect(AiRequest::query()->sole()->accepted)->toBeFalse();

    auth()->forgetGuards();
    $other = app(ApiTokens::class)->create($this->admin, 'u', ['ai:write'], 30)['secret'];
    $this->withToken($other)->postJson('/api/v1/command-window/proposal', ['command' => 'x'])->assertForbidden();
    Http::assertSentCount(1);
});

// The token's scopes limit what the window may look up, as they limit the pages behind it.
it('names no records over the API to a token that may not read them (S-1723)', function () {
    cwAiOn();
    $secret = app(ApiTokens::class)->create($this->admin, 't', ['command_window:write'], 30)['secret'];
    $this->reply = (string) json_encode(['action' => 'create_task', 'project' => null, 'title' => 'Check']);
    app()->forgetScopedInstances();

    $this->withToken($secret)->postJson('/api/v1/command-window/proposal', ['command' => 'new task'])->assertOk()
        ->assertJsonPath('outcome', 'not_allowed')->assertJsonPath('options', []);
});
