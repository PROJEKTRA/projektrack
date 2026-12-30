<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Domain;

use App\Audit\AuditLog;
use App\Licensing\EditionGate;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Edition;
use App\Modules\TenantModules;
use App\Tenancy\PlanLimit;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Mails one report to one person (S-1924), made here with the rights this person has now: the mail may have waited.
 * The period is that of the day it was due. Amounts of cost, margin and figures of people never go into a mail.
 */
class SendReport implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 3;

    public function __construct(private readonly string $tenantId, private readonly string $deliveryId)
    {
        $this->afterCommit();
    }

    public function handle(TenantContext $tenants): void
    {
        $tenants->run(Tenant::query()->findOrFail($this->tenantId), function (): void {
            $delivery = ReportDelivery::query()->find($this->deliveryId);
            if ($delivery === null || $delivery->status !== 'queued') {
                return;
            }
            $schedule = ReportSchedule::query()->findOrFail($delivery->schedule_id);
            $person = SharedDashboards::people()->find($delivery->user_id);
            // Taken off the list, gone, or the module or the license is no longer there: nothing is sent.
            if ($person === null || ! app(TenantModules::class)->isEnabled('controlling') || ! app(EditionGate::class)->allows(Edition::Business)
                || ! SharedDashboards::people()->whereKey($schedule->owner_id)->exists() || ! in_array($person->id, app(Schedules::class)->people($schedule), true)) {
                $delivery->update(['status' => 'failed']);

                return;
            }
            $before = app()->getLocale();
            // Names and texts of the report in the language of this person.
            app()->setLocale($person->preferredLocale());
            try {
                $delivery->update(['status' => $this->send($delivery, $schedule, $person)]);
            } catch (Throwable $e) {
                // The class only: the message of a transport may name the address.
                Log::warning('A report mail failed.', ['exception' => $e::class]);
                // With a queue it is tried again, with a message that says nothing; without one the other mails still have to go.
                if (config('queue.default') !== 'sync') {
                    throw new RuntimeException('The report mail could not be sent.');
                }
                $delivery->update(['status' => 'failed']);
            } finally {
                app()->setLocale($before);
            }
        });
    }

    /** @return string the status it has then */
    private function send(ReportDelivery $delivery, ReportSchedule $schedule, User $person): string
    {
        $reports = app(Reports::class);
        if (! $reports->mayOpen($person, $schedule->report, $schedule->only_for)) {
            return 'left_out';
        }
        $day = $delivery->due_at->setTimezone(app(TenantContext::class)->current()->timezone)->toDateString();
        [$from, $to] = MovingPeriod::days($schedule->period, $day);
        $address = '/controlling/reports?'.http_build_query(array_filter(['report' => $schedule->report, 'from' => $from, 'to' => $to, 'of' => $schedule->only_for]));
        $name = __("controlling:reports.{$schedule->report}");
        $mailed = in_array('mail', (new ReportReady($name, 'link', $from, $to, $address, null))->via($person), true);
        $file = null;
        try {
            $table = $reports->table($schedule->report, $person, $from, $to, $schedule->only_for);
            if ($table['rows'] === [] && ! $schedule->send_empty) {
                return 'empty';
            }
            $kind = $table['rows'] === [] ? 'empty' : 'link';
            // A file goes only by mail and only to an address its owner has confirmed; the link asks for that by itself.
            if ($kind === 'link' && $mailed && $person->hasVerifiedEmail() && in_array($schedule->report, Schedules::ATTACHED, true)) {
                $file = app(ReportFile::class)->make($table, $schedule->file_format, $person, $reports->today());
                $kind = 'file';
            }
        } catch (ValidationException) {
            // Too much for one question or one file: the page says how to narrow it.
            $kind = 'link';
        }
        // Other mails of the day may have gone out before this one.
        app(PlanLimit::class)->ensureMails('mails');
        $person->notifyNow(new ReportReady($name, $kind, $from, $to, $address, $file));
        if ($mailed) {
            app(AuditLog::class)->record('controlling.report_mailed', ['users', $person->id], ['schedule' => $schedule->id, 'report' => $schedule->report, 'from' => $from, 'to' => $to, 'file' => $kind === 'file' ? $schedule->file_format : null]);
        }

        // Who has switched mails off still has the notice in the program.
        return $mailed ? 'sent' : 'in_app';
    }

    public function failed(?Throwable $e): void
    {
        app(TenantContext::class)->run(Tenant::query()->findOrFail($this->tenantId), fn () => ReportDelivery::query()->whereKey($this->deliveryId)->where('status', 'queued')->update(['status' => 'failed']));
    }
}
