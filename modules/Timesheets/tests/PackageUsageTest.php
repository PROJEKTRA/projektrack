<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Support\Facades\DB;
use Modules\Crm\Domain\Company;
use Modules\Projects\Contracts\PackageUse;
use Modules\Projects\Domain\NoPackageUse;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkPackage;
use Modules\Timesheets\Domain\RecurringBooking;
use Modules\Timesheets\Domain\Timer;
use Modules\Timesheets\Domain\Timers;
use Modules\Timesheets\Domain\Timesheets;

/*
 * BL-055: a pasted work package is not taken back while time hangs on it.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('timesheets');
    $this->travelTo('2026-11-05 09:00:00');
    $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->admin, Role::query()->where('key', 'admin')->firstOrFail());
    $this->worker = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->worker, Role::query()->where('key', 'employee')->firstOrFail());
    $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $project = Project::query()->create(['number' => 'P-00001', 'name' => 'GG Operations', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $this->worker->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    app()->forgetScopedInstances();
    $this->base = "/projects/{$project->id}/work-packages/paste";
    $this->paste = $this->actingAs($this->admin)->postJson($this->base, ['rows' => [['name' => 'Consulting']]])->assertCreated()->json('paste_id');
    $this->package = WorkPackage::query()->sole();
});

it('refuses the undo while time is booked on a package', function () {
    app(Timesheets::class)->book($this->worker, $this->package->id, '2026-11-03', 60, null);

    $this->postJson("{$this->base}/undo", ['paste_id' => $this->paste])->assertUnprocessable()->assertJsonValidationErrors('paste_id');

    expect(WorkPackage::query()->count())->toBe(1);
});

it('refuses the undo while a timer runs on a package', function () {
    app(Timers::class)->start($this->worker, $this->package->id);

    expect(app(PackageUse::class)->used([$this->package->id]))->toBe([$this->package->id]);
    $this->postJson("{$this->base}/undo", ['paste_id' => $this->paste])->assertUnprocessable()->assertJsonValidationErrors('paste_id');

    expect(WorkPackage::query()->count())->toBe(1);
});

it('lets the database refuse when the module does not know of the use', function () {
    app(Timesheets::class)->book($this->worker, $this->package->id, '2026-11-03', 60, null);
    app()->bind(PackageUse::class, NoPackageUse::class);

    $this->postJson("{$this->base}/undo", ['paste_id' => $this->paste])->assertUnprocessable()->assertJsonValidationErrors('paste_id');

    expect(WorkPackage::query()->count())->toBe(1);
});

it('lets the database keep a package under a timer or a recurring booking (BL-103)', function (Closure $use, string $model) {
    $use($this->worker, $this->package);
    app()->bind(PackageUse::class, NoPackageUse::class);

    $this->postJson("{$this->base}/undo", ['paste_id' => $this->paste])->assertUnprocessable()->assertJsonValidationErrors('paste_id');

    expect(WorkPackage::query()->count())->toBe(1)->and($model::query()->count())->toBe(1);
})->with([
    'a running timer' => [fn (User $user, WorkPackage $package) => app(Timers::class)->start($user, $package->id), Timer::class],
    'a recurring booking' => [fn (User $user, WorkPackage $package) => RecurringBooking::query()->create(['user_id' => $user->id, 'work_package_id' => $package->id, 'weekdays' => 1, 'minutes' => 60, 'valid_from' => '2026-11-02']), RecurringBooking::class],
]);

it('takes the paste back when nothing hangs on it', function () {
    $this->postJson("{$this->base}/undo", ['paste_id' => $this->paste])->assertOk();

    expect(WorkPackage::query()->count())->toBe(0);
});

/*
 * BL-102: the packages are locked before anything is looked up, and the timers
 * and recurring bookings are read with a lock, so one started meanwhile waits for
 * the removal to end. SQLite has no row locks.
 */
it('locks the packages, then the timers and recurring bookings, before it removes anything', function () {
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = strtolower($query->sql);
    });

    $this->postJson("{$this->base}/undo", ['paste_id' => $this->paste])->assertOk();

    $first = fn (string $table, bool $lock): int|false => array_key_first(array_filter($queries, fn (string $sql): bool => str_contains($sql, $table) && str_contains($sql, 'select') && str_contains($sql, 'for update') === $lock));
    $packages = $first('work_packages', true);
    $deleted = array_key_first(array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'delete from') && str_contains($sql, 'work_packages')));

    expect($packages)->not->toBeFalse()
        ->and($first('milestones', false))->toBeGreaterThan($packages)
        ->and($first('timers', true))->toBeGreaterThan($packages)->toBeLessThan($deleted)
        ->and($first('recurring_bookings', true))->toBeGreaterThan($packages)->toBeLessThan($deleted);
})->skip(fn () => DB::getDriverName() === 'sqlite', 'SQLite has no row locks');
