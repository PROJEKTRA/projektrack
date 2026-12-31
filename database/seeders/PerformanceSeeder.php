<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Database\Seeders;

use App\Authorization\RoleManager;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Settings\Settings;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueType;
use Modules\Work\Domain\IssueTypes;
use Modules\Work\Domain\Rank;

/**
 * Synthetic load of the performance test (tests/performance): 100,000 time
 * entries of 49 people and 50,000 tasks (S-1768) in one tenant (performance
 * budget, assumption A-12).
 * Never run in production.
 */
class PerformanceSeeder extends Seeder
{
    private const int PEOPLE = 49;

    private const int COMPANIES = 200;

    private const int PROJECTS = 300;

    private const int ENTRIES = 100_000;

    private const int INVOICES = 2_000;

    private const int TASKS = 50_000;

    private const int CHANGES = 60_000;

    /** Tasks of the first project, the largest one. */
    private const int TASKS_OF_ONE = 10_000;

    /** Releases of the product that has the first project: all of them open, so the figures of each are counted anew. */
    private const int RELEASES = 5;

    public function run(): void
    {
        $this->call(E2eSeeder::class);

        $tenant = Tenant::query()->where('slug', 'e2e-company')->firstOrFail()->id;
        $now = now()->toDateTimeString();
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $owned = fn (): array => ['id' => strtolower((string) Str::ulid()), 'tenant_id' => $tenant, 'created_at' => $now, 'updated_at' => $now];
        // The person who signs in books time like everybody else.
        $me = DB::table('users')->where('email', E2eSeeder::USERS['bs']['email'])->value('id');
        // The page of the teams is closed until the company opens it and gives somebody the right.
        app(TenantContext::class)->run(Tenant::query()->findOrFail($tenant), function () use ($me): void {
            app(Settings::class)->save('timesheets', ['people_figures' => 'teams'], User::query()->whereKey($me)->sole(), only: true);
            app(RoleManager::class)->grant(Role::query()->where('key', Role::ADMIN)->sole(), ['timesheets.view_utilization']);
        });

        $hash = DB::table('users')->where('id', $me)->value('password');
        $people = [$me];
        $rows = [];
        for ($i = 1; $i < self::PEOPLE; $i++) {
            $rows[] = $user = [...$owned(), 'name' => "Person {$i}", 'email' => "person{$i}@example.test", 'email_verified_at' => $now, 'password' => $hash, 'locale' => 'bs'];
            $people[] = $user['id'];
        }
        $this->insert('users', $rows);

        $companies = [];
        $rows = [];
        for ($i = 1; $i <= self::COMPANIES; $i++) {
            $rows[] = $company = [...$owned(), 'number' => "P-{$i}", 'name' => "Customer {$i}", 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'BAM', 'payment_days' => 14, 'einvoice_format' => 'pdf'];
            $companies[] = $company['id'];
        }
        $this->insert('companies', $rows);

        $projects = [];
        $packages = [];
        $rows = [];
        $wbs = [];
        $contracts = [];
        $contractOf = [];
        for ($i = 1; $i <= self::PROJECTS; $i++) {
            $rows[] = $project = [...$owned(), 'number' => "X-{$i}", 'name' => "Project {$i}", 'company_id' => $companies[$i % self::COMPANIES], 'status' => $i % 4 === 0 ? 'closed' : 'active', 'billing_model' => 'time_and_material', 'budget_minutes' => 60_000, 'budget_minor' => 8_000_000, 'currency' => 'BAM', 'amber_percent' => 90];
            $projects[] = $project['id'];
            // Two contracts per project, for the totals per contract (S-0944, S-0945); in every fifth one the second has an agreed price (S-2046).
            $on = [];
            foreach (['A' => 30_000, 'B' => 20_000] as $key => $budget) {
                $contracts[] = $contract = [...$owned(), 'project_id' => $project['id'], 'number' => "X-{$i}-{$key}", 'contract_type' => $key === 'B' && $i % 5 === 0 ? 'fixed_price' : 'time_and_material', 'status' => 'active', 'budget_minutes' => $budget, 'rounding_minutes' => 15, 'minimum_minutes' => 0];
                $on[] = $contract['id'];
            }
            for ($p = 1; $p <= 7; $p++) {
                // Packages 1 to 3 on the first contract, 4 on the second, 5 on none; each with a plan (S-0942). Nobody works on 6 and 7 yet.
                $wbs[] = $package = [...$owned(), 'project_id' => $project['id'], 'wbs_code' => (string) $p, 'path' => sprintf('%04d', $p), 'sort_order' => $p, 'name' => "Package {$p}", 'status' => 'open', 'percent_complete' => 0, 'billable' => true, 'contract_id' => $p <= 3 ? $on[0] : ($p === 4 ? $on[1] : null), 'planned_minutes' => 12_000, 'planned_cost_minor' => 800_000];
                $packages[$project['id']][] = $package['id'];
                $contractOf[$package['id']] = $package['contract_id'];
            }
        }
        $this->insert('projects', $rows);
        $this->insert('contracts', $contracts);
        $this->insert('work_packages', $wbs);

        // Everybody works in 12 projects.
        $role = (string) ProjectRole::query()->withoutGlobalScopes()->where('tenant_id', $tenant)->where('key', 'project_lead')->firstOrFail()->id;
        $works = [];
        $rows = [];
        foreach ($people as $n => $person) {
            for ($k = 0; $k < 12; $k++) {
                $works[$n][] = $project = $projects[($n * 6 + $k) % self::PROJECTS];
                $rows[] = [...$owned(), 'project_id' => $project, 'user_id' => $person, 'project_role_id' => $role];
            }
        }
        $this->insert('project_members', $rows);

        $rows = [];
        $values = [];
        $billed = [];
        for ($i = 0; $i < self::ENTRIES; $i++) {
            $n = $i % self::PEOPLE;
            $project = $works[$n][$i % 12];
            $day = $today->subDays(intdiv($i, self::PEOPLE * 3));
            $status = $i < 3_000 ? ($i % 2 === 0 ? 'submitted' : 'draft') : 'approved';
            $rows[] = $entry = [...$owned(), 'user_id' => $people[$n], 'project_id' => $project, 'work_package_id' => $packages[$project][$i % 5], 'contract_id' => $contractOf[$packages[$project][$i % 5]], 'work_date' => $day->toDateString(), 'duration_minutes' => 90, 'billable_minutes' => 90, 'description' => "Work {$i}", 'status' => $status, 'submitted_at' => $status === 'draft' ? null : $now, 'approved_by' => $status === 'approved' ? $me : null, 'approved_at' => $status === 'approved' ? $now : null];
            if ($status === 'approved') {
                // Every fourth approved entry is on an issued invoice (S-0945).
                if ($i % 4 === 0) {
                    $billed[] = $entry['id'];
                }
                foreach (['sales' => 8_000, 'cost' => 4_000] as $kind => $hour) {
                    $values[] = [...$owned(), 'time_entry_id' => $entry['id'], 'kind' => $kind, 'source' => 'tenant', 'rate' => sprintf('%d.0000', intdiv($hour, 100)), 'currency' => 'BAM', 'minutes_valued' => 90, 'amount_minor' => intdiv($hour * 90, 60), 'valued_at' => $now];
                }
            }
            if (count($rows) === 1_000) {
                $this->insert('time_entries', $rows);
                $this->insert('time_entry_valuations', $values);
                [$rows, $values] = [[], []];
            }
        }

        $rows = [];
        $invoices = [];
        $snapshot = (string) json_encode(['lines' => [], 'groups' => [], 'notices' => []]);
        for ($i = 1; $i <= self::INVOICES; $i++) {
            $day = $today->subDays($i % 700)->toDateString();
            // Every fourth one is for the agreed price of a project.
            $n = $i % 4 === 0 ? 5 * (1 + intdiv($i, 4) % intdiv(self::PROJECTS, 5)) : null;
            $rows[] = $invoice = [...$owned(), 'project_id' => $n === null ? null : $projects[$n - 1], 'contract_number' => $n === null ? null : "X-{$n}-B", 'kind' => 'invoice', 'status' => 'finalized', 'number' => sprintf('PERF-%05d', $i), 'company_id' => $companies[($n ?? $i) % self::COMPANIES], 'issue_date' => $day, 'service_from' => $day, 'service_to' => $day, 'due_date' => $day, 'currency' => 'BAM', 'locale' => 'en', 'net_minor' => 10_000, 'tax_minor' => 1_700, 'gross_minor' => 11_700, 'paid_minor' => $i % 3 === 0 ? 0 : 11_700, 'snapshot' => $snapshot, 'content_hash' => hash('sha256', $snapshot), 'finalized_at' => $now, 'finalized_by' => $me];
            $invoices[] = $invoice['id'];
        }
        $this->insert('invoices', $rows);

        $rows = [];
        foreach ($billed as $n => $entry) {
            $rows[] = [...$owned(), 'invoice_id' => $invoices[$n % self::INVOICES], 'time_entry_id' => $entry, 'active_key' => $entry];
        }
        $this->insert('invoice_times', $rows);

        $releases = $this->product($projects[0], $today, $owned);
        app(TenantContext::class)->run(Tenant::query()->findOrFail($tenant), fn () => $this->tasks($tenant, $projects, Lists::strings($people), $today, $owned, $releases));
        $this->initiatives($projects[0], $today, $owned);
        $this->changes($tenant, is_string($me) ? $me : '', $role, $packages, $owned);
    }

    /**
     * A product with the large project (S-1933), by table: the source of the Community edition names no class of a
     * commercial module. The license of the browser tests stays on, so the pages answer.
     *
     * @param  callable(): array<string, string>  $owned
     * @return list<string> its releases, none where the module is not in the package
     */
    private function product(string $project, CarbonImmutable $today, callable $owned): array
    {
        if (! Schema::hasTable('products')) {
            return [];
        }
        DB::table('instance_licenses')->update(['is_active' => true]);
        DB::table('tenant_modules')->where('module_key', 'product')->update(['enabled' => true]);
        $this->insert('products', [$product = [...$owned(), 'name' => 'Product 1', 'key' => 'PERF', 'state' => 'active', 'color' => 'blue']]);
        $this->insert('product_projects', [[...$owned(), 'product_id' => $product['id'], 'project_id' => $project]]);
        $rows = [];
        for ($i = 0; $i < self::RELEASES; $i++) {
            $rows[] = [...$owned(), 'product_id' => $product['id'], 'name' => "Release {$i}", 'version' => "1.{$i}", 'state' => 'in_progress', 'starts_on' => $today->subDays((self::RELEASES - $i) * intdiv(700, self::RELEASES))->toDateString(), 'planned_on' => $today->addDays(($i + 1) * 30)->toDateString()];
        }
        $this->insert('product_releases', $rows);

        return array_column($rows, 'id');
    }

    /**
     * 40 initiatives under 10 goals with 4,000 tasks of the large project.
     *
     * @param  callable(): array<string, string>  $owned
     */
    private function initiatives(string $project, CarbonImmutable $today, callable $owned): void
    {
        if (! Schema::hasTable('products')) {
            return;
        }
        $of = ['product_id' => DB::table('products')->where('key', 'PERF')->value('id')];
        $days = ['starts_on' => $today->subDays(60)->toDateString(), 'ends_on' => $today->addDays(120)->toDateString()];
        $goals = array_map(fn (int $i): array => [...$owned(), ...$of, ...$days, 'title' => "Goal {$i}", 'state' => 'open'], range(1, 10));
        $this->insert('product_goals', $goals);
        $rows = array_map(fn (int $i): array => [...$owned(), ...$of, ...$days, 'title' => "Initiative {$i}", 'state' => 'in_progress', 'horizon' => ['now', 'next', 'later'][$i % 3], 'position' => $i, 'goal_id' => $goals[$i % 10]['id']], range(1, 40));
        $this->insert('product_initiatives', $rows);
        $tasks = DB::table('issues')->where('project_id', $project)->orderByDesc('no')->limit(4_000)->pluck('id')->all();
        $this->insert('product_initiative_items', array_map(fn (mixed $task, int $n): array => [...$owned(), 'initiative_id' => $rows[$n % 40]['id'], 'issue_id' => $task, 'project_id' => $project], $tasks, array_keys($tasks)));
    }

    /**
     * Years of tasks: four of five are done. Written past the domain, which would tell people about each.
     *
     * @param  list<string>  $projects
     * @param  list<string>  $people
     * @param  callable(): array<string, string>  $owned
     * @param  list<string>  $releases
     */
    private function tasks(string $tenant, array $projects, array $people, CarbonImmutable $today, callable $owned, array $releases): void
    {
        $types = app(IssueTypes::class);
        $type = array_values(array_filter($types->all(), fn (IssueType $t): bool => $t->standard === 'task'))[0];
        $workflow = $types->workflowOf($type, $projects[0]);
        $status = [];
        foreach ($workflow->statuses as $s) {
            $status[$s['category']] ??= $s['key'];
        }
        $priorities = Issue::PRIORITIES;
        $numbers = [];
        $ranks = [];
        $rows = [];
        $labels = [];
        $events = [];
        // The open tasks of the large project are partly in a sprint that runs.
        $this->insert('sprints', [$sprint = [...$owned(), 'project_id' => $projects[0], 'name' => 'Sprint 1', 'state' => 'active', 'start_date' => $today->subDays(7)->toDateString(), 'end_date' => $today->addDays(7)->toDateString(), 'started_at' => $today->subDays(7)->toDateTimeString()]]);
        for ($i = 0; $i < self::TASKS; $i++) {
            $project = $projects[$i < self::TASKS_OF_ONE ? 0 : 1 + $i % (count($projects) - 1)];
            $category = $i % 5 > 0 ? 'done' : ($i % 10 === 0 ? 'todo' : 'in_progress');
            // The newest come last; a task takes about ten days.
            $made = $today->subDays(intdiv(($i < self::TASKS_OF_ONE ? self::TASKS_OF_ONE - $i : self::TASKS - $i) * 700, $i < self::TASKS_OF_ONE ? self::TASKS_OF_ONE : self::TASKS));
            $ended = min($made->addDays(10), $today);
            $ranks[$project] = isset($ranks[$project]) ? Rank::after($ranks[$project]) : Rank::FIRST;
            $numbers[$project] = ($numbers[$project] ?? 0) + 1;
            $rows[] = $task = [...$owned(), 'project_id' => $project, 'no' => $numbers[$project], 'issue_type_id' => $type->id, 'title' => ($i % 50 === 0 ? 'Backup of ' : 'Work on ')."part {$i}", 'description' => "What has to be done in part {$i}, and how it is checked.", 'workflow_id' => $workflow->id, 'status' => $status[$category], 'status_category' => $category, 'priority' => $priorities[$i % count($priorities)], 'assignee_id' => $people[$i % self::PEOPLE], 'reporter_id' => $people[($i + 7) % self::PEOPLE], 'start_date' => $made->toDateString(), 'due_date' => $made->addDays(10)->toDateString(), 'rank' => $ranks[$project], 'sprint_id' => $i < self::TASKS_OF_ONE && $category !== 'done' && $i % 3 === 0 ? $sprint['id'] : null, 'release_id' => $i < self::TASKS_OF_ONE ? $releases[intdiv($i * self::RELEASES, self::TASKS_OF_ONE)] ?? null : null, 'points' => 1 + $i % 8, 'resolved_at' => $category === 'done' ? $ended->toDateTimeString() : null, 'lock_version' => 1, 'created_at' => $made->toDateTimeString(), 'updated_at' => $ended->toDateTimeString()];
            if ($i % 3 === 0) {
                $labels[] = [...$owned(), 'issue_id' => $task['id'], 'name' => 'label '.$i % 20];
            }
            // What the reports are made of.
            foreach (['in_progress' => [$made->addDay(), 'todo'], 'done' => [$ended, 'in_progress']] as $to => [$at, $from]) {
                if ($category === 'done' || $category === $to) {
                    $events[] = ['id' => $owned()['id'], 'tenant_id' => $tenant, 'issue_id' => $task['id'], 'actor_id' => $task['assignee_id'], 'field' => 'status_category', 'old_value' => $from, 'new_value' => $to, 'occurred_at' => min($at, $today)->toDateTimeString()];
                }
            }
            if (count($rows) === 1_000) {
                $this->insert('issues', $rows);
                $this->insert('issue_labels', $labels);
                $this->insert('issue_events', $events);
                [$rows, $labels, $events] = [[], [], []];
            }
        }
        $rows = [];
        foreach ($numbers as $project => $last) {
            $rows[] = [...$owned(), 'project_id' => $project, 'key' => 'X'.(count($rows) + 1), 'next_no' => $last + 1];
        }
        $this->insert('work_projects', $rows);
    }

    /**
     * Years of changes to projects and to other things, and a person who is a member of 200 projects (S-1810).
     * Only for speed: the entries are no chain, so the check of the log is not for this company.
     *
     * @param  array<string, list<string>>  $packages  by project
     * @param  callable(): array<string, mixed>  $owned
     */
    private function changes(string $tenant, string $me, string $role, array $packages, callable $owned): void
    {
        $member = Lists::strings(DB::table('project_members')->where('user_id', $me)->pluck('project_id')->all());
        $more = array_slice(array_values(array_diff(array_keys($packages), $member)), 0, 200 - count($member));
        $this->insert('project_members', array_map(fn (string $project): array => [...$owned(), 'project_id' => $project, 'user_id' => $me, 'project_role_id' => $role], $more));
        $all = array_merge(...array_values($packages));
        $last = DB::table('audit_log')->where('tenant_id', $tenant)->max('seq');
        $from = is_numeric($last) ? (int) $last : 0;
        $rows = [];
        for ($i = 1; $i <= self::CHANGES; $i++) {
            // Two of three are about something else, as in a real log.
            $rows[] = ['tenant_id' => $tenant, 'seq' => $from + $i, 'occurred_at' => now()->subMinutes(self::CHANGES - $i)->toDateTimeString(), 'actor_type' => 'user', 'actor_id' => $me, 'action' => $i % 3 === 0 ? 'projects.work_package.updated' : 'auth.login', 'subject_type' => $i % 3 === 0 ? 'work_packages' : 'users', 'subject_id' => $i % 3 === 0 ? $all[$i % count($all)] : $me, 'context' => '{"fields":["name"]}', 'key_id' => 'performance', 'prev_hash' => str_repeat('0', 64), 'hash' => str_repeat('0', 64)];
            if (count($rows) === 1_000) {
                $this->insert('audit_log', $rows);
                $rows = [];
            }
        }
        DB::table('audit_chain_heads')->where('tenant_id', $tenant)->update(['last_seq' => $from + self::CHANGES, 'last_hash' => str_repeat('0', 64)]);
    }

    /** @param list<array<string, mixed>> $rows */
    private function insert(string $table, array $rows): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }
}
