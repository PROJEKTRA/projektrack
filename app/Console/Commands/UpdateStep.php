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
use App\Tenancy\TenantContext;
use App\Update\Place;
use App\Update\Snapshot;
use App\Update\Updates;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Throwable;

/** The steps of an update that need the program, each started by app/Update/run.php as a process of its own (S-1879). */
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
                'put-back' => $this->say($snapshot->putBack($id, ($state['by_hand'] ?? false) === true)),
                'report' => $this->report($state, $updates),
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

    /** @param array<string, mixed> $state */
    private function report(array $state, Updates $updates): void
    {
        $byHand = ($state['by_hand'] ?? false) === true;
        $this->record($byHand ? 'update.taken_back' : 'update.failed', $state);
        if (! $byHand) {
            $step = is_string($state['failed'] ?? null) ? $state['failed'] : 'check';
            $this->toOperator(fn () => Notification::send(User::query()->whereNull('deactivated_at')->whereIn('id', DataAreas::administrators())->get(), new UpdateFailed($this->text($state, 'from'), $this->text($state, 'to'), $step)));
        }
        $updates->forget();
    }

    /**
     * For the operator; that the work since was undone concerns every company.
     *
     * @param  array<string, mixed>  $state
     */
    private function record(string $action, array $state): void
    {
        $seconds = fn (string $from, string $to): int => is_int($state[$from] ?? null) && is_int($state[$to] ?? null) ? max(0, $state[$to] - $state[$from]) : 0;
        $context = ['from' => $state['from'], 'to' => $state['to'], 'seconds' => $seconds('started', 'finished'), 'closed_seconds' => $seconds('closed', 'opened'), ...(isset($state['failed']) ? ['step' => $state['failed']] : [])];
        $write = function () use ($action, $context, $state): void {
            app(AuditLog::class)->record($action, null, $context, User::query()->find($this->text($state, 'by')));
        };
        if ($action !== 'update.taken_back') {
            $this->toOperator($write);

            return;
        }
        foreach (Tenant::query()->get() as $tenant) {
            app(TenantContext::class)->run($tenant, $write);
        }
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
