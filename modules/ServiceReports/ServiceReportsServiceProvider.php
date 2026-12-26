<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports;

use App\Automation\Automations;
use App\Dashboard\Dashboard;
use App\DataReset\DataAreas;
use App\Privacy\PersonalRecords;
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
use Modules\ServiceReports\Domain\ReportAutomation;
use Modules\ServiceReports\Domain\ReportEvents;
use Modules\ServiceReports\Domain\Reports;
use Modules\ServiceReports\Domain\ServiceReport;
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
        $this->app->tag([ReportEvents::class], ClientEvents::TAG);
    }

    public function boot(): void
    {
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('reports', ['service_reports', 'service_report_files'], ['projects', 'time'], fn (): int => ServiceReport::query()->whereNotNull('approved_at')->count());
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->app->make(Automations::class)->add('service_reports', ReportAutomation::class);
        $this->app->make(Dashboard::class)->step('service_reports', 'service_reports:dashboard.step', fn (): string => route('service_reports.index', absolute: false), fn (): bool => ServiceReport::query()->exists());
        $this->loadViewsFrom(__DIR__.'/resources/views', 'service_reports');
        // A change of the time after a report marks it outdated (S-0957).
        Event::listen(TimeApproved::class, fn (TimeApproved $event) => $this->app->make(Reports::class)->outdate($event));
    }
}
