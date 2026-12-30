<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Audit\AuditLog;
use App\Branding\Brand;
use App\I18n\Strings;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** What a company set for its service desk: numbers, the words customers read for a status, and names of staff. */
final class Desk
{
    private ?DeskSettings $row = null;

    /** @var array<string, array{public: string, pauses: bool}>|null by "workflow|status" */
    private ?array $statuses = null;

    public function __construct(private readonly TenantContext $tenant, private readonly AuditLog $audit, private readonly Brand $brand, private readonly Strings $strings) {}

    public function settings(): DeskSettings
    {
        return $this->row ??= DeskSettings::query()->first() ?? new DeskSettings;
    }

    /** The next number. Call it inside the transaction that saves the request: it waits for the one before. */
    public function nextNumber(): int
    {
        DeskSettings::query()->insertOrIgnore(['id' => (new DeskSettings)->newUniqueId(), 'tenant_id' => $this->tenant->id(), 'next_number' => DeskSettings::FIRST_NUMBER, 'staff_names' => 'team', 'created_at' => now(), 'updated_at' => now()]);
        $row = DeskSettings::query()->lockForUpdate()->firstOrFail();
        $number = $row->next_number;
        $row->update(['next_number' => $number + 1]);

        return $number;
    }

    /** @param array{staff_names: string, shows_owner: bool, deputies_take: bool, welcome: array<string, string>|null, reopen_days: int} $values */
    public function save(array $values, User $actor): void
    {
        DB::transaction(function () use ($values, $actor): void {
            $row = DeskSettings::query()->lockForUpdate()->first() ?? new DeskSettings;
            $row->fill($values);
            $changed = array_values(array_intersect(array_keys($values), array_keys($row->getDirty())));
            if ($row->exists && $changed === []) {
                return;
            }
            $row->save();
            $this->row = null;
            $this->audit->record('servicedesk.settings_changed', $row, ['fields' => $changed], $actor);
        });
    }

    /** The word of the portal for a status of a workflow. */
    public function publicOf(string $workflowId, string $status, string $category): string
    {
        return $this->statuses()["{$workflowId}|{$status}"]['public'] ?? self::usual($category);
    }

    /** Whether the clocks of a request stand still while its task is in this status (S-1900). */
    public function pauses(string $workflowId, string $status): bool
    {
        return $this->statuses()["{$workflowId}|{$status}"]['pauses'] ?? false;
    }

    /** @return array<string, array{public: string, pauses: bool}> */
    private function statuses(): array
    {
        return $this->statuses ??= PublicStatus::query()->get()->mapWithKeys(fn (PublicStatus $s): array => ["{$s->workflow_id}|{$s->status}" => ['public' => $s->public_status, 'pauses' => $s->pauses]])->all();
    }

    /** The word as long as nobody chose another one. */
    public static function usual(string $category): string
    {
        return match ($category) {
            'done' => 'solved',
            'in_progress' => 'in_work',
            default => 'received',
        };
    }

    /**
     * The words customers read and where the clocks stand still, by workflow and status. Only what differs from the usual is kept.
     *
     * @param  list<array{workflow_id: string, status: string, category: string, public_status: string, pauses: bool}>  $chosen
     */
    public function saveStatuses(array $chosen, User $actor): void
    {
        DB::transaction(function () use ($chosen, $actor): void {
            foreach ($chosen as $c) {
                $key = ['workflow_id' => $c['workflow_id'], 'status' => $c['status']];
                $c['public_status'] === self::usual($c['category']) && ! $c['pauses']
                    ? PublicStatus::query()->where($key)->delete()
                    : PublicStatus::query()->updateOrCreate($key, ['public_status' => $c['public_status'], 'pauses' => $c['pauses']]);
            }
            $this->audit->record('servicedesk.statuses_changed', ['service_public_statuses', null], ['statuses' => count($chosen)], $actor);
        });
        $this->statuses = null;
    }

    /** What a customer reads as the name of somebody of the company (S-1896): never more than the company allows. */
    public function staffName(?string $name): string
    {
        $name = trim((string) $name);

        return match ($name === '' ? 'team' : $this->settings()->staff_names) {
            'full' => $name,
            'first' => explode(' ', $name)[0],
            default => $this->strings->get('servicedesk:portal.team', ['company' => $this->brand->forCustomers()['name']]),
        };
    }

    /**
     * A text by language: the own language, then that of the company, then any.
     *
     * @param  array<string, string>|null  $texts
     */
    public function text(?array $texts, ?string $locale = null): string
    {
        $texts = array_filter($texts ?? [], fn (string $text): bool => $text !== '');

        return $texts[$locale ?? app()->getLocale()] ?? $texts[$this->tenant->current()->default_locale] ?? array_values($texts)[0] ?? '';
    }
}
