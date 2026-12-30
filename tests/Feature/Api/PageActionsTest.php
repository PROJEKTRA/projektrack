<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\OpenApiDocument;
use App\Auth\Confirmation;
use App\Http\Middleware\GuardApiRequest;
use App\SharedLinks\SharedLinks;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Routing\RedirectController;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;

/*
 * S-1873: whatever a page can do has an endpoint. A route that writes needs one of the same name ("api.v1." before it,
 * "admin." left out), or a line below. An endpoint that no app may use counts too: it says so itself.
 */

/** Endpoints with a name of their own. */
const PA_TWINS = [
    'admin.users.list.check' => 'users.list',
    'admin.users.words' => 'users.update',
    'admin.users.days' => 'users.update',
    'admin.users.data.export' => 'users.data',
    'admin.outside_people.find' => 'outside_people.data',
    'appearance.update' => 'me.update',
    'profile.update' => 'me.update',
    'start.update' => 'me.update',
    'notification-settings.update' => 'me.notifications.update',
    'notifications.open' => 'notifications.read',
    'tour.seen' => 'me.tour',
    'setup.basics.update' => 'company.update',
    'setup.samples.store' => 'samples.store',
    'setup.samples.destroy' => 'samples.destroy',
    'timesheets.approvals.decide' => 'timesheets.decide',
    'timesheets.offline.store' => 'timesheets.book',
    'dashboard.steps.' => 'getting_started.',
    'work.filters.tile' => 'views.tile',
    'expenses.approvals.paid_back' => 'expenses.paid_back',
    'expenses.approvals.paid_back.undo' => 'expenses.paid_back.undo',
    'projects.contracts.quotas' => 'projects.contracts.quotas.update',
    'projects.copy' => 'projects.templates.copy',
    'projects.template' => 'projects.templates.keep',
    'projects.reports.' => 'projects.status_reports.',
    'admin.integrations.apps.' => 'connections.apps.',
    'admin.integrations.chat.store' => 'connections.chat.set',
    'admin.integrations.chat.' => 'connections.chat.',
    'admin.integrations.providers.destroy' => 'connections.providers.destroy',
    'admin.integrations.webhooks.' => 'connections.webhooks.',
    'rates.job_role' => 'rates.job_roles.store',
    'rates.update_job_role' => 'rates.job_roles.update',
    'rates.delete_job_role' => 'rates.job_roles.destroy',
    'rates.project_role' => 'rates.project_roles.store',
    'rates.remove_project_role' => 'rates.project_roles.destroy',
    'rates.store' => 'rates.rules.store',
    'rates.end' => 'rates.rules.end',
    'rates.exchange' => 'rates.exchange.store',
];

/** Only on the page, and why. A name with a dot at its end stands for all that begin so. */
const PA_ONLY_PAGES = [
    // Sign-in, and whatever opens an account.
    'login.' => 'signing in', 'logout' => 'signing out', 'passkey.' => 'signing in', 'passkeys.' => 'keys of the own account',
    'password.' => 'the own password, and the confirmation of a person', 'user-password.update' => 'the own password', 'verification.send' => 'the own address',
    'two-factor.' => 'the second factor', 'users.two-factor.reset' => 'the second factor of somebody', 'sso.disconnect' => 'an account of another provider',
    'sessions.destroy' => 'the own devices', 'sessions.destroy-one' => 'the own devices', 'signup.' => 'a new company, before there is an account', 'profile.destroy' => 'the end of the own account',
    'admin.users.password_link' => 'a way to the password of somebody', 'admin.users.set_password' => 'the password of somebody',
    // What an app may do is decided by a person.
    'api-tokens.' => 'tokens', 'oauth.decide' => 'consent for apps', 'oauth.revoke' => 'consent for apps', 'oauth.token' => 'is an endpoint itself', 'settings.apps.withdraw' => 'consent for apps', 'preview.' => 'looking as another person',
    // Nobody else is asked for a secret, and what leaves for a provider of AI is chosen by a person.
    'admin.integrations.providers.store' => 'secret of a provider', 'einvoice_inbound.mailbox.' => 'password of a mailbox', 'service_desk.mailboxes.' => 'password of a mailbox', 'ai.providers.store' => 'secret of a provider', 'ai.providers.update' => 'secret of a provider', 'ai.providers.destroy' => 'providers of AI', 'ai.providers.try' => 'a question to a provider',
    'ai.update' => 'what is sent to a provider', 'ai.uses.update' => 'what is sent to a provider',
    'admin.license.store' => 'the license of the installation', 'admin.license.trial' => 'the trial of the installation', 'admin.addresses.primary' => 'the main address of the company', 'admin.sign_in_networks.update' => 'from where people get in', 'admin.data_reset.' => 'wiping data (S-1743)', 'admin.updates.' => 'the software of the installation, changed by a person (S-1878)',
    'crm.companies.vat_check' => 'a question to a public office, asked by a person',
    // No action of its own, or an address that is none of the pages.
    'start.skip' => 'hints of the start page', 'invoices.live_sample' => 'picture beside the form',
    'automation_pro.hook' => 'is an endpoint itself', 'licensing.' => 'the shop of the maker, on no other installation', 'shared.' => 'people without an account', 'portal.' => 'people of a customer, who get no token (S-1970)', 'service_desk.stop.' => 'people without an account', 'service_desk.rating.' => 'people without an account',
];

/** @return array<string, RouteDefinition> what a page can change, by name */
function paWrites(): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RouteDefinition $route): bool => ! str_starts_with($route->uri(), 'api/') && array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) !== [] && ! is_a((string) $route->getControllerClass(), RedirectController::class, true))
        ->keyBy(fn (RouteDefinition $route): string => $route->getName() ?? $route->uri())->all();
}

/** The line of a list that is about this route. */
function paLine(string $name, array $list): ?string
{
    return array_find(array_keys($list), fn (string $line): bool => $line === $name || (str_ends_with($line, '.') && str_starts_with($name, $line)));
}

function paHasEndpoint(string $name): bool
{
    $line = paLine($name, PA_TWINS);
    $own = $line === null ? [] : [str_ends_with($line, '.') ? PA_TWINS[$line].substr($name, strlen($line)) : PA_TWINS[$line]];

    return array_any([...$own, $name, preg_replace('/^admin\./', '', $name)], fn (?string $twin): bool => Route::has("api.v1.{$twin}"));
}

it('has an endpoint for each action of a page, or a reason why not (S-1873)', function () {
    $missing = array_values(array_filter(array_keys(paWrites()), fn (string $name): bool => ! paHasEndpoint($name) && paLine($name, PA_ONLY_PAGES) === null));

    expect($missing)->toBe([]);
});

it('closes an endpoint to apps when its page asks a person to confirm (review of 0.31, F-4)', function () {
    $open = [];
    foreach (paWrites() as $name => $page) {
        $asks = array_any($page->gatherMiddleware(), fn (mixed $m): bool => $m === RequirePassword::class || (is_string($m) && str_starts_with($m, Confirmation::MARKER)));
        $line = paLine($name, PA_TWINS);
        foreach ($asks ? array_unique([$name, (string) preg_replace('/^admin\./', '', $name), ...($line === null ? [] : [str_ends_with($line, '.') ? PA_TWINS[$line].substr($name, strlen($line)) : PA_TWINS[$line]])]) : [] as $twin) {
            $endpoint = Route::getRoutes()->getByName("api.v1.{$twin}");
            if ($endpoint !== null && ! GuardApiRequest::needsPerson($endpoint)) {
                $open[] = $twin;
            }
        }
    }

    expect($open)->toBe([]);
});

it('finds an action without an endpoint (S-1873)', function () {
    Route::post('new-action', fn () => null)->name('new.action');
    Route::getRoutes()->refreshNameLookups();

    expect(array_key_exists('new.action', paWrites()))->toBeTrue()->and(paHasEndpoint('new.action'))->toBeFalse()->and(paLine('new.action', PA_ONLY_PAGES))->toBeNull();
});

it('keeps no line for a route that is not there, or that has its endpoint (S-1873)', function () {
    $names = array_keys(paWrites());
    $left = fn (array $list, Closure $needed): array => array_values(array_filter(array_keys($list), fn (string $line): bool => ! array_any($names, fn (string $name): bool => paLine($name, $list) === $line && $needed($name))));

    expect($left(PA_TWINS, fn (string $name): bool => paHasEndpoint($name)))->toBe([])
        ->and($left(PA_ONLY_PAGES, fn (string $name): bool => ! paHasEndpoint($name)))->toBe([]);
})->skip(fn (): bool => ! is_dir(base_path('ee/modules')), 'Needs the commercial editions');

it('says that a body is required only when a field of it is (S-1873)', function () {
    $paths = app(OpenApiDocument::class)->build()['paths'];
    $wrong = [];
    foreach ($paths as $path => $methods) {
        foreach ($methods as $method => $operation) {
            foreach ($operation['requestBody']['content'] ?? [] as $content) {
                if ($operation['requestBody']['required'] !== (($content['schema']['required'] ?? []) !== [])) {
                    $wrong[] = "{$method} {$path}";
                }
            }
        }
    }

    expect($wrong)->toBe([]);
});

it('lets nobody make a link without saying for whom it is (BL-156)', function () {
    $recipient = array_find((new ReflectionMethod(SharedLinks::class, 'create'))->getParameters(), fn (ReflectionParameter $one): bool => $one->getName() === 'recipient');

    expect($recipient?->isOptional())->toBeFalse();
});
