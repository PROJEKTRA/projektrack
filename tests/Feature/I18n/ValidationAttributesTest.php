<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\I18n\StringCatalog;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Validator;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;

/*
 * A validation message names the field in words, never by the key of the form
 * field ("Polje period to ..."). The names come from `validation.attributes.*`:
 * shared ones in core, the others in the language files of the module.
 */

describe('attribute names in validation messages', function () {
    $person = function (string $role): User {
        $user = User::factory()->withTwoFactor()->create(['locale' => 'bs']);
        app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

        return $user;
    };

    it('names the fields of a project form in words', function () use ($person) {
        app(TenantModules::class)->enable('projects');

        $errors = $this->actingAs($person('admin'))->postJson('/projects', [])->assertUnprocessable()->json('errors');

        expect($errors['name'][0])->toBe('Polje ime je obavezno.')
            ->and($errors['company_id'][0])->toBe('Polje klijent je obavezno.')
            ->and($errors['billing_model'][0])->toBe('Polje model fakturisanja je obavezno.');
    });

    it('names a field of a module that only that module knows, also inside a list', function () use ($person) {
        app(TenantModules::class)->enable('projects');
        $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Beispiel GmbH', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
        $project = Project::query()->create(['number' => 'P-00001', 'name' => 'GG Operations', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);

        $errors = $this->actingAs($person('admin'))->postJson("/projects/{$project->id}/work-packages/paste", ['rows' => [
            ['name' => 'Design', 'planned_minutes' => 'abc'],
            ['name' => ''],
        ]])->assertUnprocessable()->json('errors');

        expect($errors['rows.0.planned_minutes'][0])->toBe('Polje planirani rad u minutama mora biti cijeli broj.')
            ->and($errors['rows.1.name'][0])->toBe('Polje ime je obavezno.');
    });

    it('names the fields of another module the same way', function () use ($person) {
        app(TenantModules::class)->enable('rates');

        $errors = $this->actingAs($person('controller'))->postJson('/rates/surcharges', [])->assertUnprocessable()->json('errors');

        expect($errors['mode'][0])->toBe('Polje način obračuna je obavezno.')
            ->and($errors['valid_from'][0])->toBe('Polje početak važenja je obavezno.');
    });

    it('names the fields of a workflow in words', function () use ($person) {
        app(TenantModules::class)->enable('workflow');
        app()->forgetScopedInstances();

        $errors = $this->actingAs($person('admin'))->postJson('/workflows', [])->assertUnprocessable()->json('errors');

        expect($errors['name'][0])->toBe('Polje ime je obavezno.')
            ->and($errors['template'][0])->toBe('Polje šablon je obavezno.');
    });

    it('names a field in a list like the field itself', function () {
        App::setLocale('bs');

        $errors = Validator::make(
            ['lines' => [['description' => '']], 'recipients' => ['x'], 'levels' => [['texts' => [['title' => '']]]]],
            ['lines.*.description' => 'required', 'recipients.*' => 'email', 'levels.*.texts.*.title' => 'required'],
        )->errors();

        expect($errors->first('lines.0.description'))->toBe('Polje opis je obavezno.')
            ->and($errors->first('recipients.0'))->toBe('Polje primaoci mora biti važeća e-mail adresa.')
            ->and($errors->first('levels.0.texts.0.title'))->toBe('Polje naslov je obavezno.');
    });

    it('defines a name once, because the validator knows no module, and writes it without a final period', function () {
        $components = [];

        foreach (app(StringCatalog::class)->messages('en') as $identifier => $message) {
            if (preg_match('/^([a-z_]+):validation\.attributes\.(.+)$/', $identifier, $match) === 1) {
                $components[$match[2]][] = $match[1];
                expect($message)->not->toEndWith('.');
            }
        }

        expect(array_filter($components, fn (array $in): bool => count($in) > 1))->toBe([]);
    });
});
