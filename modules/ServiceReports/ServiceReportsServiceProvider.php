<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports;

use App\Automation\Automations;
use App\Backup\QueuedMails;
use App\Dashboard\Dashboard;
use App\DataReset\DataAreas;
use App\Models\Tenant;
use App\Modules\TenantModules;
use App\Privacy\ContactRecords;
use App\Privacy\PersonalRecords;
use App\SavedViews\ListSource;
use App\Tenancy\TenantContext;
use App\Update\WorkSince;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\Crm\Contracts\ClientEvents;
use Modules\Projects\Contracts\PackageReferences;
use Modules\ServiceReports\Contracts\ApprovedReports;
use Modules\ServiceReports\Contracts\ReportDocuments;
use Modules\ServiceReports\Contracts\ReportInvoices;
use Modules\ServiceReports\Domain\ApprovedDocuments;
use Modules\ServiceReports\Domain\InvoiceSource;
use Modules\ServiceReports\Domain\NoInvoices;
use Modules\ServiceReports\Domain\PackageReports;
use Modules\ServiceReports\Domain\PersonalReports;
use Modules\ServiceReports\Domain\QueuedReports;
use Modules\ServiceReports\Domain\ReportAutomation;
use Modules\ServiceReports\Domain\ReportDeliveries;
use Modules\ServiceReports\Domain\ReportEvents;
use Modules\ServiceReports\Domain\Reports;
use Modules\ServiceReports\Domain\ServiceReport;
use Modules\ServiceReports\Http\ReportViews;
use Modules\Timesheets\Contracts\TimeApproved;

/**
 * Service reports with frozen content, as PDF and CSV (S-0953, S-0954, S-0957).
 */
class ServiceReportsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // For invoices drafted from approved reports (S-0961); the invoicing module gives the invoices of reports.
        $this->app->bind(ApprovedReports::class, InvoiceSource::class);
        // For customers who approve a report (PRD-REP-10).
        $this->app->bind(ReportDocuments::class, ApprovedDocuments::class);
        $this->app->bindIf(ReportInvoices::class, NoInvoices::class);
        // A paste of work packages is not taken back while a report is made for one of them (BL-102).
        $this->app->tag([PackageReports::class], PackageReferences::TAG);
        $this->app->tag([PersonalReports::class], PersonalRecords::TAG);
        $this->app->tag([ReportViews::class], ListSource::TAG);
        $this->app->tag([ReportEvents::class], ClientEvents::TAG);
        // Mailed reports (S-1837): what a contact may ask for, and what waited at a backup is not sent after a restore (BL-036).
        $this->app->tag([ReportDeliveries::class], ContactRecords::TAG);
        $this->app->tag([QueuedReports::class], QueuedMails::TAG);
        $this->app->bind('service_reports.numbered', fn (): array => ['service_reports']);
        $this->app->tag(['service_reports.numbered'], WorkSince::NUMBERED);
    }

    public function boot(): void
    {
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('reports', ['service_reports', 'service_report_files', 'service_report_deliveries', 'report_looks', 'report_templates'], ['projects', 'time'], fn (): int => ServiceReport::query()->whereNotNull('approved_at')->count());
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        Artisan::command('projektrack:service-reports:prune', function (): int {
            foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
                try {
                    // A switched-off module rests.
                    app(TenantContext::class)->run($tenant, fn (): int => app(TenantModules::class)->isEnabled('service_reports') ? app(ReportDeliveries::class)->prune() : 0);
                } catch (\Throwable $e) {
                    // One company that fails must not stop the others.
                    report($e);
                }
            }

            return 0;
        })->purpose('Replace the addresses of mailed service reports after 365 days');
        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command('projektrack:service-reports:prune')->dailyAt('04:55')->withoutOverlapping(30));
        $this->app->make(Automations::class)->add('service_reports', ReportAutomation::class);
        $this->app->make(Dashboard::class)->step('service_reports', 'service_reports:dashboard.step', fn (): string => route('service_reports.index', absolute: false), fn (): bool => ServiceReport::query()->exists());
        $this->loadViewsFrom(__DIR__.'/resources/views', 'service_reports');
        // A change of the time after a report marks it outdated (S-0957).
        Event::listen(TimeApproved::class, fn (TimeApproved $event) => $this->app->make(Reports::class)->outdate($event));
    }
}
