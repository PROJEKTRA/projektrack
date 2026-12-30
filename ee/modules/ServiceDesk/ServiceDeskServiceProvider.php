<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk;

use App\Automation\Happened;
use App\Backup\QueuedMails;
use App\DataReset\DataAreas;
use App\Models\User;
use App\Notifications\NoticeGuard;
use App\Privacy\ContactRecords;
use App\Privacy\PersonalRecords;
use App\Users\PersonDeleting;
use App\Users\PersonLeft;
use App\Users\PersonReturned;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\Crm\Contracts\ClientArchived;
use Modules\Crm\Contracts\ClientPanel;
use Modules\Crm\Contracts\ProspectErased;
use Modules\ServiceDesk\Domain\ContactRequests;
use Modules\ServiceDesk\Domain\CustomerCard;
use Modules\ServiceDesk\Domain\CustomerPart;
use Modules\ServiceDesk\Domain\CustomerWords;
use Modules\ServiceDesk\Domain\Desk;
use Modules\ServiceDesk\Domain\PersonalRequests;
use Modules\ServiceDesk\Domain\PortalAccounts;
use Modules\ServiceDesk\Domain\QueuedCustomerMails;
use Modules\ServiceDesk\Domain\RequestGuard;
use Modules\ServiceDesk\Domain\Requests;
use Modules\ServiceDesk\Domain\Visitor;
use Modules\Work\Contracts\TaskGone;
use Modules\Work\Contracts\TaskPanel;

/** Requests of customers and their portal (E16, ADR-0012, Business edition). */
class ServiceDeskServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(Desk::class);
        $this->app->scoped(Visitor::class);
        $this->app->bind(TaskPanel::class, CustomerPart::class);
        $this->app->bind(ClientPanel::class, CustomerCard::class);
        $this->app->tag([PersonalRequests::class], PersonalRecords::TAG);
        $this->app->tag([ContactRequests::class], ContactRecords::TAG);
        $this->app->tag([QueuedCustomerMails::class], QueuedMails::TAG);
        $this->app->tag([RequestGuard::class], NoticeGuard::TAG);
    }

    public function boot(): void
    {
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('projects', ['service_requests', 'service_messages', 'service_message_files', 'service_events', 'service_mails', 'service_mail_stops', 'service_places', 'service_public_statuses', 'request_types']);
        $this->app->make(DataAreas::class)->add('customers', ['portal_accounts']);
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        Event::listen(Happened::class, fn (Happened $event) => $this->app->make(Requests::class)->onWork($event));
        Event::listen(TaskGone::class, fn (TaskGone $event) => $this->app->make(Requests::class)->onGone($event));
        Event::listen(ClientArchived::class, fn (ClientArchived $event) => $this->app->make(PortalAccounts::class)->closeAll($event->companyId, $event->actor));
        // Also while the module is off: an access that ended stays ended.
        Event::listen(PersonLeft::class, fn (PersonLeft $event) => $this->app->make(PortalAccounts::class)->personLeft($event->person, $event->by));
        Event::listen(PersonDeleting::class, fn (PersonDeleting $event) => $this->app->make(PortalAccounts::class)->refuseDeletion($event->person));
        Event::listen(ProspectErased::class, fn (ProspectErased $event) => $this->app->make(CustomerWords::class)->forgetCompany($event->companyId, $event->actor));
        Event::listen(PersonReturned::class, fn (PersonReturned $event) => $this->app->make(PortalAccounts::class)->personReturned($event->person));
        Event::listen(PasswordReset::class, function (PasswordReset $event): void {
            // Only the link of an invitation: a reset of the password confirms no customer.
            if ($event->user instanceof User && config('fortify.passwords') === 'invites') {
                $this->app->make(PortalAccounts::class)->accepted($event->user);
            }
        });
    }
}
