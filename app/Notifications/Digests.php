<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Notifications;

use App\I18n\Formats;
use App\Models\AppNotification;
use App\Models\NotificationPreference;
use App\Models\Tenant;
use App\Models\User;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The daily digest e-mail (PRD-CORE-07): one e-mail per person and day at
 * about 07:00 in the person's time zone (else the tenant's), listing the
 * notices of the types the person set to digest that were not e-mailed yet.
 * A sent notice carries emailed_at, so nothing is mailed twice.
 */
final class Digests
{
    /** Local hour at which the digest is due; the run is hourly, so people in half-hour zones get it at 07:30. */
    public const int HOUR = 7;

    public function __construct(
        private readonly TenantContext $tenants,
        private readonly Formats $formats,
        private readonly Settings $settings,
        private readonly NotificationTypes $types,
    ) {}

    /**
     * Queue the digest of everyone whose local time is in the digest hour and
     * who has something to read. Returns how many were queued.
     */
    public function dispatchDue(CarbonInterface $now): int
    {
        $queued = 0;

        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            $queued += $this->tenants->run($tenant, function () use ($tenant, $now): int {
                if ($this->settings->get('core.email_notifications') !== true) {
                    return 0;
                }

                $count = 0;
                $users = User::query()
                    ->whereNull('deactivated_at')
                    ->whereIn('id', NotificationPreference::query()
                        ->where('channel', NotificationPreferences::CHANNEL)
                        ->where('frequency', NotificationPreferences::DIGEST)
                        ->select('user_id'))
                    ->orderBy('id')
                    ->get();

                foreach ($users as $user) {
                    if ($now->setTimezone($this->formats->for($user)->timezone)->hour === self::HOUR && $this->unsent($user, $now)->exists()) {
                        SendDigest::dispatch($tenant->id, $user->id);
                        $count++;
                    }
                }

                return $count;
            });
        }

        return $queued;
    }

    /**
     * E-mail the digest of one person, in the current tenant, once: the
     * notices are claimed (marked as sent) in a short transaction first, so a
     * second worker finds nothing and no row lock is held while the mail goes
     * out. A failed send releases the claim, so the retry sends them. Returns
     * whether an e-mail went out.
     */
    public function send(User $user, CarbonInterface $now): bool
    {
        if ($user->deactivated_at !== null || $this->settings->get('core.email_notifications') !== true) {
            return false;
        }

        $notices = DB::transaction(function () use ($user, $now) {
            $notices = $this->unsent($user, $now)->orderBy('created_at')->orderBy('id')->lockForUpdate()->get();
            $all = $notices;
            // A notice may be hours old: ask again whether the person may still open its subject.
            $notices = $this->stillOpen($user, $notices);

            // Those left out are marked as handled too, so that they are not tried again.
            if ($all->isNotEmpty()) {
                AppNotification::query()->whereIn('id', $all->modelKeys())->update(['emailed_at' => $now]);
            }

            return $notices;
        });

        if ($notices->isEmpty()) {
            return false;
        }

        try {
            $user->notifyNow(new NotificationDigest(array_values($notices->all())));
        } catch (Throwable $e) {
            AppNotification::query()->whereIn('id', $notices->modelKeys())->update(['emailed_at' => null]);

            throw $e;
        }

        return true;
    }

    /**
     * @param  Collection<int, AppNotification>  $notices
     * @return Collection<int, AppNotification>
     */
    private function stillOpen(User $user, Collection $notices): Collection
    {
        /** @var array<string, NoticeGuard> $guards */
        $guards = [];
        foreach (app()->tagged(NoticeGuard::TAG) as $guard) {
            /** @var NoticeGuard $guard */
            $guards[$guard->subject()] = $guard;
        }

        return $notices->filter(fn (AppNotification $notice): bool => $notice->subject_type === null || ! isset($guards[$notice->subject_type]) || $guards[$notice->subject_type]->mayOpen($user, (string) $notice->subject_id))->values();
    }

    /**
     * Notices of the last day (counted in the person's calendar, so a day of
     * 25 hours loses nothing) that are not e-mailed and whose type is in
     * digest, since the person chose it.
     *
     * @return Builder<AppNotification>
     */
    private function unsent(User $user, CarbonInterface $now): Builder
    {
        $table = (new AppNotification)->getTable();
        $from = $now->setTimezone($this->formats->for($user)->timezone)->subDay()->utc();

        return AppNotification::query()
            ->where('user_id', $user->id)
            ->whereNull('emailed_at')
            // Security notices go at once, whatever is stored.
            ->whereNotIn('type', array_column(array_filter($this->types->all(), fn (array $type): bool => $type['mandatory']), 'type'))
            ->where('created_at', '>=', $from)
            ->whereExists(fn (QueryBuilder $choice) => $choice
                ->selectRaw('1')
                ->from('notification_preferences as choice')
                ->whereColumn('choice.tenant_id', "{$table}.tenant_id")
                ->whereColumn('choice.user_id', "{$table}.user_id")
                ->whereColumn('choice.type', "{$table}.type")
                ->where('choice.channel', NotificationPreferences::CHANNEL)
                ->where('choice.frequency', NotificationPreferences::DIGEST)
                ->whereColumn("{$table}.created_at", '>=', 'choice.updated_at'));
    }
}
