<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Authorization\Permissions;
use App\Authorization\UserType;
use App\Files\FileStore;
use App\I18n\Formats;
use App\Models\StoredFile;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;

/** How much one person, one machine and all customers together may send (S-1992). What is too much waits or is refused with the time when it goes on. */
final readonly class Limits
{
    public const string PERMISSION = 'servicedesk.portal.manage';

    /** From here on staff hear that the share of the storage is nearly used. */
    private const int NEARLY = 80;

    private const int MB = 1024 * 1024;

    public function __construct(private Desk $desk, private Robot $robot, private Permissions $permissions, private TenantContext $tenant) {}

    /** @throws LimitReached */
    public function request(User $account): void
    {
        $limit = $this->desk->settings()->limit_requests;
        $this->account($account, 'subject', 'limit_requests', ServiceRequest::query()->where('requester_id', $account->id)->where('channel', 'portal')->where('arrived_at', '>', now()->subHour())->orderByDesc('arrived_at')->skip($limit - 1)->value('arrived_at'));
    }

    /** @throws LimitReached */
    public function message(User $account): void
    {
        $limit = $this->desk->settings()->limit_messages;
        $this->account($account, 'body', 'limit_messages', ServiceMessage::query()->where('author_id', $account->id)->where('side', 'customer')->where('by_mail', false)->where('written_at', '>', now()->subHour())->orderByDesc('written_at')->skip($limit - 1)->value('written_at'));
    }

    /**
     * Whether this mail waits for a person although it could go on by itself.
     *
     * @param  string  $as  request or message: what would become of it
     * @return string|null a key of servicedesk:mail.reason
     */
    public function mail(string $from, string $as): ?string
    {
        $settings = $this->desk->settings();
        $went = fn (string ...$as) => InboundMail::query()->whereIn('status', $as);
        $many = $as === 'request'
            ? $went('request')->where('email', $from)->where('created_at', '>', now()->subDay())->count() >= $settings->limit_sender
            : $went('message')->where('email', $from)->where('created_at', '>', now()->subHour())->count() >= $settings->limit_messages;
        // Only what went on by itself counts: strangers cannot use up the day of the customers.
        $why = $many ? 'too_many' : ($went('request', 'message')->whereNull('decided_by')->where('created_at', '>', now()->subDay())->count() >= $settings->limit_mails ? 'company_day' : null);
        $why === null || $this->tell('mails', []);

        return $why;
    }

    /** Whether so many bytes from customers still fit into their share of the storage. */
    public function hasRoom(int $bytes): bool
    {
        ['used' => $used, 'share' => $share] = $this->bytes();
        if ($used + $bytes > $share * self::NEARLY / 100) {
            $this->tell('storage', ['percent' => min(100, intdiv(100 * ($used + $bytes), max(1, $share)))]);
        }

        return $used + $bytes <= $share;
    }

    /** @return array{used: int, share: int} in MB, for the page of the settings */
    public function storage(): array
    {
        ['used' => $used, 'share' => $share] = $this->bytes();

        return ['used' => intdiv($used + self::MB - 1, self::MB), 'share' => intdiv($share, self::MB)];
    }

    /** Somebody was stopped: outside of what was rolled back with it. */
    public function reached(User $account): void
    {
        $this->tell('account', ['name' => $account->name]);
    }

    /** @return array{used: int, share: int} */
    private function bytes(): array
    {
        // Files by mail stand under the technical account. The text of mails that wait counts too: strangers write it.
        $robot = $this->robot->find()?->id;
        $customers = User::query()->select('id')->where(fn ($q) => $q->where('user_type', UserType::Portal)->when($robot !== null, fn ($q) => $q->orWhere('id', $robot)));

        return ['used' => (int) StoredFile::query()->whereIn('uploaded_by', $customers)->sum('size_bytes') + (int) InboundMail::query()->sum('text_bytes'), 'share' => intdiv(app(FileStore::class)->quotaMb() * self::MB * config()->integer('uploads.portal_share', 50), 100)];
    }

    /** @throws LimitReached */
    private function account(User $account, string $field, string $text, mixed $oldest): void
    {
        if (! $oldest instanceof CarbonInterface) {
            return;
        }
        // Never a second too early.
        $time = $oldest->copy()->addHour()->addSeconds(59)->startOfMinute()->setTimezone(app(Formats::class)->for($account)->timezone)->format('H:i');
        throw LimitReached::withMessages([$field => __("servicedesk:portal.{$text}", ['time' => $time])]);
    }

    /**
     * Once a day for each kind.
     *
     * @param  array<string, scalar>  $arguments
     */
    private function tell(string $kind, array $arguments): void
    {
        if (! Cache::add("service-desk-limit:{$this->tenant->id()}:{$kind}", true, now()->addDay())) {
            return;
        }
        foreach (User::query()->whereNull('deactivated_at')->whereNotIn('user_type', [UserType::Portal, UserType::Service])->get() as $person) {
            if ($this->permissions->allows($person, self::PERMISSION)) {
                $person->notify(new LimitNotice($kind, $arguments));
            }
        }
    }
}
