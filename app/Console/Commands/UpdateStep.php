<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Console\Commands;

use App\Audit\AuditLog;
use App\DataReset\DataAreas;
use App\Doctor\Doctor;
use App\Doctor\DoctorAccess;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\UpdateFailed;
use App\Notifications\UpdateTakenBack;
use App\Tenancy\TenantContext;
use App\Update\Place;
use App\Update\Snapshot;
use App\Update\Updates;
use App\Update\WorkSince;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Throwable;

/**
 * The steps of an update that need the program, each started by app/Update/run.php as a process of its own (S-1879).
 *
 * @phpstan-import-type Since from WorkSince
 */
class UpdateStep extends Command
{
    protected $signature = 'projektrack:update:step {step}';

    protected $description = 'One step of an update; started by the update itself';

    protected $hidden = true;

    public function handle(Updates $updates, Snapshot $snapshot, Place $place): int
    {
        $state = Updates::state($place);
        $id = $state['id'] ?? null;
        if ($state === null || ! is_string($id) || ! Updates::active($place)) {
            $this->error('No update runs.');

            return self::FAILURE;
        }
        try {
            match ($this->argument('step')) {
                'prepare' => $updates->prepare(),
                'snapshot' => $this->say($snapshot->make($id, alone: true)),
                'migrate' => $this->migrate(),
                'finish' => $this->finish($state),
                'put-back' => $this->putBack($id, ($state['by_hand'] ?? false) === true, $snapshot),
                'report' => $this->report($state, $updates, WorkSince::kept($snapshot->sinceFile($id))),
                default => throw new RuntimeException('There is no such step.'),
            };
        } catch (Throwable $e) {
            // Goes into the log of the update on this server, never into a mail.
            $this->error(get_class($e).': '.$e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** @param array<string, string> $kept */
    private function say(array $kept): void
    {
        foreach ($kept as $name => $value) {
            $this->line(__($name).': '.$value);
        }
    }

    private function putBack(string $id, bool $byHand, Snapshot $snapshot): void
    {
        $this->say($snapshot->putBack($id, $byHand));
        $since = WorkSince::kept($snapshot->sinceFile($id));
        if ($since === null) {
            return;
        }
        $closed = count(array_filter($since['people'], fn (array $p): bool => $p['closed'] !== null));
        $changed = count(array_filter($since['people'], fn (array $p): bool => $p['password'] !== null));
        $this->line("Accounts closed since the update that stay closed: {$closed}. People who changed the password since and set a new one at the next sign-in: {$changed}.");
        $this->line('Tokens, shared links, connected programs, passkeys and invitations have ended: give them anew.');
        if ($since['unread'] !== []) {
            $this->warn('What was done since the update could not be read from: '.implode(', ', $since['unread']).'. Look at the accounts, passwords and numbers yourself.');
        }
    }

    private function migrate(): void
    {
        foreach (['migrate' => ['--force' => true], 'projektrack:permissions:sync' => [], 'projektrack:strings:cache' => []] as $command => $arguments) {
            if ($this->call($command, $arguments) !== self::SUCCESS) {
                throw new RuntimeException("{$command} failed.");
            }
        }
    }

    /** @param array<string, mixed> $state */
    private function finish(array $state): void
    {
        $this->record('update.finished', $state);
        Cache::put(Doctor::REQUESTED_KEY, true, now()->addHour());
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  Since|null  $since
     */
    private function report(array $state, Updates $updates, ?array $since): void
    {
        if (($state['by_hand'] ?? false) === true) {
            $this->takenBack($state, $since);
        } else {
            $this->record('update.failed', $state);
            $step = is_string($state['failed'] ?? null) ? $state['failed'] : 'check';
            $this->toOperator(fn () => Notification::send($this->administrators(), new UpdateFailed($this->text($state, 'from'), $this->text($state, 'to'), $step)));
        }
        $updates->clear();
    }

    /**
     * That the work since was undone concerns every company: each learns what of its own.
     *
     * @param  array<string, mixed>  $state
     * @param  Since|null  $since
     */
    private function takenBack(array $state, ?array $since): void
    {
        $at = CarbonImmutable::createFromTimestamp(is_int($state['since'] ?? null) ? $state['since'] : 0, config()->string('app.timezone'))->format('Y-m-d H:i');
        $tell = [];
        foreach (Tenant::query()->get() as $tenant) {
            app(TenantContext::class)->run($tenant, function () use ($state, $since, $tenant, $at, &$tell): void {
                $of = $since === null ? ['unread' => ['*']] : WorkSince::of($since, $tenant->id);
                // Who typed the command on the server is not known; it need not be who started the update.
                app(AuditLog::class)->record('update.taken_back', null, [...$this->facts($state), 'by' => 'console', ...$of]);
                $numbers = array_merge(...array_values($of['numbers'] ?? []));
                $tell[] = [$tenant, new UpdateTakenBack($this->text($state, 'from'), $at, array_diff($of['unread'], ['users', 'audit_log']) === [] ? $numbers : null)];
            });
        }
        // A mail that cannot be sent does not write the entries again.
        foreach ($tell as [$tenant, $notice]) {
            rescue(fn () => app(TenantContext::class)->run($tenant, fn () => Notification::send($this->administrators(), $notice)));
        }
    }

    /** @return Collection<int, User> of the company this runs in */
    private function administrators(): Collection
    {
        return User::query()->whereNull('deactivated_at')->whereIn('id', DataAreas::administrators())->get();
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function facts(array $state): array
    {
        $seconds = fn (string $from, string $to): int => is_int($state[$from] ?? null) && is_int($state[$to] ?? null) ? max(0, $state[$to] - $state[$from]) : 0;

        return ['from' => $state['from'], 'to' => $state['to'], 'seconds' => $seconds('started', 'finished'), 'closed_seconds' => $seconds('closed', 'opened'), ...(isset($state['failed']) ? ['step' => $state['failed']] : [])];
    }

    /** @param array<string, mixed> $state */
    private function record(string $action, array $state): void
    {
        $this->toOperator(fn () => app(AuditLog::class)->record($action, null, $this->facts($state), User::query()->find($this->text($state, 'by'))));
    }

    private function toOperator(callable $do): void
    {
        $operator = app(DoctorAccess::class)->operatorTenant();
        if ($operator !== null) {
            app(TenantContext::class)->run($operator, fn () => $do());
        }
    }

    /** @param array<string, mixed> $state */
    private function text(array $state, string $key): string
    {
        return is_string($state[$key] ?? null) ? $state[$key] : '';
    }
}
