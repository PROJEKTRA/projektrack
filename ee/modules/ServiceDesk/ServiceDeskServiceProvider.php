<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk;

use App\Ai\UseCase;
use App\Ai\UseCases;
use App\Automation\Automations;
use App\Automation\Happened;
use App\Backup\QueuedMails;
use App\Dashboard\Dashboard;
use App\DataReset\DataAreas;
use App\Integrations\WebhookEvents;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\LeavingNote;
use App\Modules\ModuleEnabled;
use App\Modules\TenantModules;
use App\Notifications\NoticeGuard;
use App\Privacy\ContactRecords;
use App\Privacy\PersonalRecords;
use App\SavedViews\ListSource;
use App\Search\SearchSource;
use App\Tenancy\TenantContext;
use App\Users\PersonDeleting;
use App\Users\PersonLeft;
use App\Users\PersonReturned;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\Crm\Contracts\ClientArchived;
use Modules\Crm\Contracts\ClientEvents;
use Modules\Crm\Contracts\ClientPanel;
use Modules\Crm\Contracts\ProspectErased;
use Modules\EinvoiceInbound\Contracts\ReadsMailbox;
use Modules\Projects\Contracts\CustomerHold;
use Modules\ServiceDesk\Console\FetchMails;
use Modules\ServiceDesk\Contracts\PortalCustomers;
use Modules\ServiceDesk\Contracts\PortalQuestions;
use Modules\ServiceDesk\Contracts\RequestCustomers;
use Modules\ServiceDesk\Domain\Clocks;
use Modules\ServiceDesk\Domain\ContactRequests;
use Modules\ServiceDesk\Domain\CustomerCard;
use Modules\ServiceDesk\Domain\CustomerPart;
use Modules\ServiceDesk\Domain\CustomersOfPortal;
use Modules\ServiceDesk\Domain\CustomersOfTasks;
use Modules\ServiceDesk\Domain\CustomerWords;
use Modules\ServiceDesk\Domain\Desk;
use Modules\ServiceDesk\Domain\DeskAutomation;
use Modules\ServiceDesk\Domain\DeskOpen;
use Modules\ServiceDesk\Domain\DeskStart;
use Modules\ServiceDesk\Domain\Handover;
use Modules\ServiceDesk\Domain\NoQuestions;
use Modules\ServiceDesk\Domain\PersonalRequests;
use Modules\ServiceDesk\Domain\PortalAccount;
use Modules\ServiceDesk\Domain\PortalAccounts;
use Modules\ServiceDesk\Domain\QueuedCustomerMails;
use Modules\ServiceDesk\Domain\Ratings;
use Modules\ServiceDesk\Domain\ReplyDraft;
use Modules\ServiceDesk\Domain\RequestGuard;
use Modules\ServiceDesk\Domain\RequestHooks;
use Modules\ServiceDesk\Domain\RequestLabels;
use Modules\ServiceDesk\Domain\RequestMailboxes;
use Modules\ServiceDesk\Domain\Requests;
use Modules\ServiceDesk\Domain\RequestsInHistory;
use Modules\ServiceDesk\Domain\RequestsOfProject;
use Modules\ServiceDesk\Domain\RequestType;
use Modules\ServiceDesk\Domain\ServiceMailbox;
use Modules\ServiceDesk\Domain\ServicePlace;
use Modules\ServiceDesk\Domain\Sorter;
use Modules\ServiceDesk\Domain\TargetSet;
use Modules\ServiceDesk\Domain\Visitor;
use Modules\ServiceDesk\Http\LeadStaffToDesk;
use Modules\ServiceDesk\Http\RequestSearchSource;
use Modules\ServiceDesk\Http\RequestViews;
use Modules\Work\Contracts\TaskGone;
use Modules\Work\Contracts\TaskPanel;
use Modules\Work\Contracts\TimeLabels;

/** Requests of customers and their portal (E16, ADR-0012, Business edition). */
class ServiceDeskServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(Desk::class);
        $this->app->scoped(DeskOpen::class);
        $this->app->scoped(Visitor::class);
        $this->app->bind(PortalCustomers::class, CustomersOfPortal::class);
        $this->app->bind(TaskPanel::class, CustomerPart::class);
        $this->app->bind(TimeLabels::class, RequestLabels::class);
        $this->app->tag([RequestSearchSource::class], SearchSource::TAG);
        $this->app->tag([RequestViews::class], ListSource::TAG);
        $this->app->bind(ClientPanel::class, CustomerCard::class);
        $this->app->bind(RequestCustomers::class, CustomersOfTasks::class);
        $this->app->bindIf(PortalQuestions::class, NoQuestions::class);
        $this->app->tag([PersonalRequests::class], PersonalRecords::TAG);
        $this->app->tag([ContactRequests::class], ContactRecords::TAG);
        $this->app->tag([QueuedCustomerMails::class], QueuedMails::TAG);
        $this->app->tag([RequestGuard::class], NoticeGuard::TAG);
        $this->app->tag([RequestsInHistory::class], ClientEvents::TAG);
        $this->app->tag([RequestHooks::class], WebhookEvents::TAG);
        $this->app->tag([RequestsOfProject::class], CustomerHold::TAG);
        $this->app->tag([RequestMailboxes::class], ReadsMailbox::TAG);
        $this->app->tag([DeskOpen::class], LeavingNote::TAG);
    }

    public function boot(): void
    {
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('projects', ['service_requests', 'service_messages', 'service_message_files', 'service_events', 'service_mails', 'service_mail_stops', 'service_places', 'service_public_statuses', 'service_queues', 'service_queue_people', 'service_hours', 'service_target_sets', 'service_clocks', 'service_covers', 'service_handovers', 'service_ratings', 'service_sortings', 'request_types', 'service_mailboxes', 'service_inbound_mails', 'service_inbound_files', 'service_blocked_senders']);
        $this->app->make(DataAreas::class)->add('customers', ['portal_accounts']);
        $this->app->make(Automations::class)->add('servicedesk', DeskAutomation::class);
        $this->app->make(UseCases::class)->add(new UseCase(ReplyDraft::USE, 'customer', ['texts']));
        $this->app->make(UseCases::class)->add(new UseCase(Sorter::USE, 'internal', ['texts'], fields: true));
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        // For pages other modules add to the portal (S-2071).
        $this->app->make(Router::class)->aliasMiddleware('portal.staff', LeadStaffToDesk::class);
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->loadRoutesFrom(__DIR__.'/Http/mail-routes.php');
        $this->commands([FetchMails::class]);
        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command(FetchMails::class)->everyFiveMinutes()->withoutOverlapping(30));
        Event::listen(Happened::class, fn (Happened $event) => $this->app->make(Requests::class)->onWork($event));
        Event::listen(TaskGone::class, fn (TaskGone $event) => $this->app->make(Requests::class)->onGone($event));
        // What ran out while the module was off is stored as missed, and told in one summary (S-1998).
        Event::listen(ModuleEnabled::class, function (ModuleEnabled $event): void {
            if ($event->module === 'servicedesk') {
                $this->app->make(Clocks::class)->scan(summary: true);
            }
        });
        // Targets are counted, not ticked: once a minute somebody looks which have run out (ADR-0007, 13).
        Artisan::command('projektrack:servicedesk:clocks {--all : Count every running clock anew, by the calendar of today}', function (): void {
            $all = $this->option('all') === true;
            foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
                try {
                    app(TenantContext::class)->run($tenant, function () use ($all): void {
                        if (app(TenantModules::class)->isEnabled('servicedesk')) {
                            // What it keeps of one company must not count for the next.
                            app()->forgetInstance(Desk::class);
                            app(Clocks::class)->scan($all);
                            $all || app(Handover::class)->scan();
                        }
                    });
                } catch (\Throwable $e) {
                    // One company does not hold up the others.
                    report($e);
                }
            }
        })->purpose('Tell which requests are about to miss a target or have missed it, and hand those of who is away to the deputy');
        Artisan::command('projektrack:servicedesk:ratings', function (): void {
            foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
                try {
                    app(TenantContext::class)->run($tenant, function (): void {
                        if (app(TenantModules::class)->isEnabled('servicedesk')) {
                            app()->forgetInstance(Desk::class);
                            app(Ratings::class)->scan();
                        }
                    });
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        })->purpose('Ask contacts how satisfied they are with requests that were closed a day ago');
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('projektrack:servicedesk:ratings')->everyFifteenMinutes()->withoutOverlapping(30);
            $schedule->command('projektrack:servicedesk:clocks')->everyMinute()->withoutOverlapping(10);
            // A day off that was taken back brings a target forward.
            $schedule->command('projektrack:servicedesk:clocks --all')->dailyAt('00:20')->withoutOverlapping(60);
        });
        // The first day (S-1988): its own list on the page of the service desk.
        foreach ([
            'project' => ['crm.companies.index', fn (): bool => ServicePlace::query()->exists()],
            'kinds' => ['service_desk.settings.types.index', fn (): bool => RequestType::query()->where('active', true)->exists()],
            'mailbox' => ['service_desk.mailboxes.index', fn (): bool => ServiceMailbox::query()->exists()],
            'targets' => ['service_desk.settings.targets.index', fn (): bool => TargetSet::query()->exists()],
            'contact' => ['crm.companies.index', fn (): bool => PortalAccount::query()->exists()],
        ] as $step => [$page, $done]) {
            $this->app->make(Dashboard::class)->step('servicedesk', "servicedesk:start.{$step}", fn (): string => route($page, absolute: false), $done, DeskStart::PAGE);
        }
        Event::listen(ClientArchived::class, fn (ClientArchived $event) => $this->app->make(PortalAccounts::class)->closeAll($event->companyId, $event->actor));
        // Also while the module is off: an access that ended stays ended.
        Event::listen(PersonLeft::class, fn (PersonLeft $event) => $this->app->make(PortalAccounts::class)->personLeft($event->person, $event->by));
        Event::listen(PersonDeleting::class, fn (PersonDeleting $event) => $this->app->make(PortalAccounts::class)->refuseDeletion($event->person));
        Event::listen(ProspectErased::class, fn (ProspectErased $event) => $this->app->make(CustomerWords::class)->forgetCompany($event->companyId, $event->actor, $event->emails));
        Event::listen(PersonReturned::class, fn (PersonReturned $event) => $this->app->make(PortalAccounts::class)->personReturned($event->person));
        Event::listen(PasswordReset::class, function (PasswordReset $event): void {
            // Only the link of an invitation: a reset of the password confirms no customer.
            if ($event->user instanceof User && config('fortify.passwords') === 'invites') {
                $this->app->make(PortalAccounts::class)->accepted($event->user);
            }
        });
    }
}
