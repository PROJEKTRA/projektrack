<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Authorization\RoleManager;
use App\Licensing\InstanceId;
use App\Licensing\InstanceLicense;
use App\Licensing\LicenseToken;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Modules\Automation\Domain\Rule;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Contact;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackage;
use Modules\ServiceDesk\Domain\Placing;
use Modules\ServiceDesk\Domain\PortalAccount;
use Modules\ServiceDesk\Domain\PortalAccounts;
use Modules\ServiceDesk\Domain\RequestType;
use Modules\ServiceDesk\Domain\ServiceClock;
use Modules\ServiceDesk\Domain\ServiceHours;
use Modules\ServiceDesk\Domain\ServiceMessage;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\ServiceDesk\Domain\TargetSet;
use Modules\Work\Contracts\Tasks;

/* What the tests of the service desk share: a license, staff, two customers and their people in the portal. */

/** The module with a license for 12 people, and Amra as administrator. */
function deskOn(int $seats = 12): void
{
    // E-mails go out at once, also where the environment has a queue.
    config(['queue.default' => 'sync']);
    Notification::fake();
    // Each request starts anew, as on a server: who asks is read again.
    Event::listen(RequestHandled::class, function (RequestHandled $event): void {
        $event->request->route()?->flushController();
        app()->forgetScopedInstances();
    });
    app(TenantContext::class)->current()->update(['timezone' => 'Europe/Sarajevo']);
    $file = sys_get_temp_dir().'/instance-id-'.bin2hex(random_bytes(6));
    app()->bind(InstanceId::class, fn () => new InstanceId($file));
    $pair = sodium_crypto_sign_keypair();
    $day = fn (int $days): string => now()->addDays($days)->startOfDay()->toIso8601ZuluString();
    config(['license-keys.keys' => [['kid' => 'k', 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)), 'valid_from' => $day(-30), 'valid_until' => $day(400), 'status' => 'active']]]);
    app()->forgetScopedInstances();
    app(InstanceLicense::class)->install(LicenseToken::encode([
        'addons' => [], 'features' => [], 'binding' => ['domains' => ['localhost'], 'instance_id' => app(InstanceId::class)->get()], 'customer' => ['id' => 'lc_1', 'name' => 'Primjer d.o.o.'],
        'edition' => 'business', 'plan' => 'founding_customer_business', 'issued_at' => $day(-10), 'not_before' => $day(-10), 'expires_at' => $day(300),
        'grace' => ['expiry_days' => 14], 'iss' => 'projektra-licensing', 'kid' => 'k', 'license_id' => 'lic_01JD8QA2H6W4C8E0G2J4L6N8Q0', 'seats' => ['full' => $seats, 'light' => 0], 'serial' => 3, 'status' => 'active', 'v' => 1,
    ], sodium_crypto_sign_secretkey($pair)));
    app()->forgetScopedInstances();
    app(TenantModules::class)->enable('work');
    app(TenantModules::class)->enable('servicedesk');
    app()->forgetScopedInstances();
}

function deskUser(string $role, string $name): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => $name]);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

/** Somebody with exactly these rights in the whole company. */
function deskOnly(string $name, string ...$rights): User
{
    $role = Role::query()->create(['key' => $key = 'only_'.Role::query()->count(), 'name' => $name, 'user_type' => 'full', 'requires_two_factor' => false]);
    app(RoleManager::class)->grant($role, array_values($rights));

    return deskUser($key, $name);
}

/** A customer; its language is the one of its documents. */
function deskCustomer(string $name, string $locale = 'en'): string
{
    return app(Companies::class)->create([
        'company' => ['name' => $name, 'kind' => 'customer', 'document_locale' => $locale, 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'BA', 'vat_id' => null],
        'address' => ['line1' => 'Ulica 2', 'city' => 'Travnik', 'postal_code' => '72270', 'country_code' => 'BA'],
    ], test()->amra)->id;
}

function deskContact(string $companyId, string $name, ?string $email = null): Contact
{
    return Contact::query()->create(['company_id' => $companyId, 'first_name' => $name, 'last_name' => 'Synthetic', 'email_normalized' => $email ?? strtolower($name).'@example.com']);
}

/** @return array{0: Project, 1: WorkPackage} */
function deskProject(string $companyId, string $name, User ...$members): array
{
    $project = Project::query()->create(['number' => 'P-'.str_pad((string) (Project::query()->count() + 1), 5, '0', STR_PAD_LEFT), 'name' => $name, 'company_id' => $companyId, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    foreach ($members as $member) {
        deskJoin($member, $project);
    }

    return [$project, app(WorkBreakdown::class)->add($project, ['name' => 'Requests', 'billable' => true], null)];
}

function deskJoin(User $user, Project $project): void
{
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    app()->forgetScopedInstances();
}

/** Somebody of a customer who has set a password already. */
function deskPerson(Contact $contact, bool $seesAll = false): User
{
    $accounts = app(PortalAccounts::class);
    $tie = $accounts->invite($contact->id, $seesAll, test()->amra);
    $user = User::query()->findOrFail($tie->user_id);
    $tie->refresh()->confirmed_at === null && $accounts->confirm($tie, $user);
    app()->forgetScopedInstances();

    return $user->refresh();
}

function deskTie(User $person, ?string $companyId = null): PortalAccount
{
    return PortalAccount::query()->where('user_id', $person->id)->when($companyId, fn ($q) => $q->where('company_id', $companyId))->sole();
}

/** Where the requests of a customer land from now on. */
function deskPlace(string $companyId, ?string $projectId, ?string $packageId = null, ?string $typeId = null): void
{
    app(Placing::class)->remember($companyId, $typeId, $projectId, $packageId, test()->amra);
}

/** @param array<string, mixed> $more */
function deskAsk(User $person, string $subject = 'Printer does not print', array $more = []): ServiceRequest
{
    test()->actingAs($person)->post('/portal/requests', ['subject' => $subject, 'body' => 'It hums and stops.', ...$more])->assertSessionHasNoErrors()->assertRedirect();
    app()->forgetScopedInstances();

    return ServiceRequest::query()->orderByDesc('number')->firstOrFail();
}

/** An answer of staff who have read everything so far. */
function deskReply(User $staff, ServiceRequest $request, string $text, bool $wait = false): TestResponse
{
    return test()->actingAs($staff)->post("/service-desk/requests/{$request->id}/messages", ['body' => $text, 'wait' => $wait, 'seen' => ServiceMessage::query()->where('service_request_id', $request->id)->orderByDesc('id')->value('id')]);
}

/** Notifications go their real way from here on. */
function deskRealNotices(): void
{
    app()->forgetInstance(ChannelManager::class);
    Notification::clearResolvedInstance(ChannelManager::class);
}

/**
 * @param  list<array<string, mixed>>  $questions
 * @param  array<string, mixed>  $more
 */
function deskKind(string $name, array $questions = [], array $more = []): RequestType
{
    test()->actingAs(test()->amra)->post('/service-desk/settings/kinds', [
        'name' => ['en' => $name], 'description' => [], 'icon' => 'wrench', 'issue_type_id' => null, 'priority' => 'high', 'questions' => $questions, 'only_requester' => false, 'active' => true, ...$more,
    ])->assertSessionHasNoErrors();

    return RequestType::query()->orderByDesc('id')->firstOrFail();
}

/** @return array<string, mixed> */
function deskQuestion(string $kind, string $label, bool $required = false, string ...$options): array
{
    return ['id' => null, 'kind' => $kind, 'label' => ['en' => $label], 'required' => $required, 'field_id' => null, 'options' => array_map(fn (string $o): array => ['id' => null, 'label' => ['en' => $o]], array_values($options))];
}

/** An instant by the clock on the wall in Sarajevo. */
function deskAt(string $local): CarbonImmutable
{
    return CarbonImmutable::parse($local, 'Europe/Sarajevo')->utc();
}

/**
 * Monday to Friday, 08:00 to 16:00 in Sarajevo.
 *
 * @param  array<string, mixed>  $more
 * @return array<string, mixed>
 */
function deskHoursInput(array $more = []): array
{
    return ['name' => 'Office', 'timezone' => 'Europe/Sarajevo', 'region' => 'none', 'company_days' => false, 'week' => [...array_fill(0, 5, [['from' => '08:00', 'to' => '16:00']]), [], []], 'days' => [], ...$more];
}

/** @param array<string, mixed> $more */
function deskHours(array $more = [], ?ServiceHours $hours = null): ServiceHours
{
    test()->actingAs(test()->amra);
    $input = deskHoursInput($more);
    ($hours === null ? test()->post('/service-desk/settings/hours', $input) : test()->put("/service-desk/settings/hours/{$hours->id}", $input))->assertSessionHasNoErrors()->assertRedirect();

    return $hours?->refresh() ?? ServiceHours::query()->orderByDesc('id')->firstOrFail();
}

/**
 * A reply within an hour and a solution within a day for "high".
 *
 * @param  array<string, array{reply: int|float|null, solve: int|null}>|null  $targets
 * @return array<string, mixed>
 */
function deskTargetsInput(ServiceHours $hours, ?array $targets = null, string $for = 'all', ?string $id = null, int $warn = 75): array
{
    return ['for' => $for, 'for_id' => $id, 'service_hours_id' => $hours->id, 'targets' => $targets ?? ['high' => ['reply' => 60, 'solve' => 480]], 'warn_percent' => $warn];
}

/**
 * @param  array<string, array{reply: int|null, solve: int|null}>|null  $targets
 * @param  array<string, mixed>  $more
 */
function deskTargets(ServiceHours $hours, ?array $targets = null, string $for = 'all', ?string $id = null, int $warn = 75, array $more = []): TargetSet
{
    test()->actingAs(test()->amra)->post('/service-desk/settings/targets', [...deskTargetsInput($hours, $targets, $for, $id, $warn), ...$more])->assertSessionHasNoErrors()->assertRedirect();

    return TargetSet::query()->orderByDesc('id')->firstOrFail();
}

function deskContract(Project $project, string $number, WorkPackage $package, ?string $from, ?string $to): Contract
{
    $contract = Contract::query()->create(['project_id' => $project->id, 'number' => $number, 'contract_type' => 'maintenance', 'status' => 'active', 'start_date' => $from, 'end_date' => $to]);
    $package->update(['contract_id' => $contract->id]);

    return $contract;
}

/** When a clock is due, by the clock in Sarajevo. */
function deskDue(ServiceRequest $request, string $kind): ?string
{
    return ServiceClock::query()->where('service_request_id', $request->id)->where('kind', $kind)->sole()->due_at?->setTimezone('Europe/Sarajevo')->format('Y-m-d H:i');
}

/**
 * A rule of the whole company that is on.
 *
 * @param  list<array{do: string, settings: array<string, mixed>}>  $steps
 * @param  array<string, string>  $on
 */
function deskRule(User $by, string $trigger, array $steps, array $on = []): Rule
{
    $name = 'Rule '.(Rule::query()->count() + 1);
    test()->actingAs($by)->post('/automation', ['name' => $name, 'project_id' => null, 'trigger' => $trigger, 'on' => $on, 'query' => '', 'steps' => $steps])->assertSessionHasNoErrors()->assertRedirect();
    $rule = Rule::query()->where('name', $name)->sole();
    test()->put("/automation/{$rule->id}/switch", ['enabled' => true])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();

    return $rule->refresh();
}

/** The workflow the tasks of requests follow. */
function deskIssueWorkflow(): string
{
    return app(Tasks::class)->workflows()[0]['id'];
}
