<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\ClientLooks;

/**
 * Looks with a name (S-1853). The nearest counts: that of the draft, else that of the customer, else that of the
 * company. They change the look only; what is printed, and in which order, is the same in all of them.
 *
 * @phpstan-type Choice array{value: string, options: list<array{value: string, text: string}>, follows: string|null, url: string}
 */
final class DocumentLooks implements ClientLooks
{
    public const int MAX = 20;

    public const int MAX_NAME = 60;

    public function __construct(private readonly AuditLog $audit) {}

    /**
     * The look a document takes; null for that of the company. One that was deleted is as none.
     *
     * @return array{layout: string, color?: string, font?: string, size?: string, logo_position?: string, logo_size?: string, header_line?: string, footer_line?: string}|null
     */
    public function nearest(?string $companyId, ?string $lookId): ?array
    {
        $look = ($lookId === null ? null : DocumentLook::query()->find($lookId)) ?? $this->ofCustomer($companyId);

        return $look === null ? null : self::clean($look->options);
    }

    private function ofCustomer(?string $companyId): ?DocumentLook
    {
        $id = $companyId === null ? null : CustomerLook::query()->where('company_id', $companyId)->first()?->document_look_id;

        return $id === null ? null : DocumentLook::query()->find($id);
    }

    /**
     * @param  array<array-key, mixed>  $options
     * @return array{layout: string, color?: string, font?: string, size?: string, logo_position?: string, logo_size?: string, header_line?: string, footer_line?: string}
     */
    public static function clean(array $options): array
    {
        $layout = $options['layout'] ?? null;

        return ['layout' => in_array($layout, Seller::LAYOUTS, true) ? $layout : 'classic', ...InvoiceDesign::ownOptions($options)];
    }

    /** @return list<array{id: string, name: string, customers: int, layout: string, color: string|null, font: string|null, size: string|null, logo_position: string|null, logo_size: string|null, header_line: string|null, footer_line: string|null}> */
    public function all(): array
    {
        $used = [];
        foreach (CustomerLook::query()->get(['id', 'document_look_id']) as $choice) {
            $used[$choice->document_look_id] = ($used[$choice->document_look_id] ?? 0) + 1;
        }

        return array_values(DocumentLook::query()->orderBy('name')->get()->map(function (DocumentLook $look) use ($used): array {
            $o = self::clean($look->options);

            return [
                'id' => $look->id, 'name' => $look->name, 'customers' => $used[$look->id] ?? 0, 'layout' => $o['layout'],
                'color' => $o['color'] ?? null, 'font' => $o['font'] ?? null, 'size' => $o['size'] ?? null, 'logo_position' => $o['logo_position'] ?? null, 'logo_size' => $o['logo_size'] ?? null,
                'header_line' => $o['header_line'] ?? null, 'footer_line' => $o['footer_line'] ?? null,
            ];
        })->all());
    }

    /** @param array<array-key, mixed> $options */
    public function save(?DocumentLook $look, string $name, array $options, User $actor): DocumentLook
    {
        $taken = fn (): never => throw ValidationException::withMessages(['name' => __('invoices:looks.taken')]);

        try {
            return DB::transaction(function () use ($look, $name, $options, $actor, $taken): DocumentLook {
                // One at a time, so a name is taken once and the number of looks holds.
                $all = DocumentLook::query()->orderBy('id')->lockForUpdate()->get();
                if ($all->contains(fn (DocumentLook $other): bool => $other->id !== $look?->id && mb_strtolower($other->name) === mb_strtolower($name))) {
                    $taken();
                }
                if ($look === null && $all->count() >= self::MAX) {
                    throw ValidationException::withMessages(['name' => __('invoices:looks.too_many', ['count' => self::MAX])]);
                }
                $before = $look === null ? null : ['name' => $look->name, ...self::clean($look->options)];
                $values = ['name' => $name, 'options' => self::clean($options)];
                if ($look === null) {
                    $look = DocumentLook::query()->create($values);
                } else {
                    $look->update($values);
                }
                $this->audit->record('invoices.look_saved', $look, ['changes' => ['from' => $before, 'to' => ['name' => $name, ...$values['options']]]], $actor);

                return $look;
            });
        } catch (UniqueConstraintViolationException) {
            // Somebody was faster, or the database takes "Café" and "Cafe" for one name.
            $taken();
        }
    }

    /** Customers and drafts that had it take the look that is next for them; what was issued keeps it. */
    public function remove(DocumentLook $look, User $actor): void
    {
        DB::transaction(function () use ($look, $actor): void {
            $customers = CustomerLook::query()->where('document_look_id', $look->id)->count();
            $look->delete();
            $this->audit->record('invoices.look_removed', $look, ['name' => $look->name, 'customers' => $customers, 'look' => self::clean($look->options)], $actor);
        });
    }

    public function choose(string $companyId, ?string $lookId, User $actor): void
    {
        DB::transaction(function () use ($companyId, $lookId, $actor): void {
            $choice = CustomerLook::query()->where('company_id', $companyId)->lockForUpdate()->first();
            $before = $choice?->document_look_id;
            if ($before === $lookId) {
                return;
            }
            if ($lookId === null) {
                $choice->delete();
            } else {
                CustomerLook::query()->updateOrCreate(['company_id' => $companyId], ['document_look_id' => $lookId]);
            }
            $this->audit->record('invoices.customer_look_changed', null, ['company_id' => $companyId, 'from' => $before, 'to' => $lookId], $actor);
        });
    }

    /** The id as it is kept, of a look that is there; null when none was chosen. */
    public function known(mixed $id): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }
        // A database may tell capitals apart.
        $look = is_string($id) && Str::isUlid($id) ? DocumentLook::query()->find(strtolower($id)) : null;

        return $look->id ?? throw ValidationException::withMessages(['look' => __('invoices:looks.unknown')]);
    }

    public function of(string $companyId, User $user): ?array
    {
        if (! app(TenantModules::class)->isEnabled('invoices') || ! $user->can('invoices.view') || ! $user->can('invoices.create')) {
            return null;
        }

        return $this->choice(CustomerLook::query()->where('company_id', $companyId)->first()?->document_look_id, null, route('invoices.looks.customer', $companyId, absolute: false));
    }

    /** @return Choice|null what a draft of this customer can choose from; null while there is no look */
    public function ofDraft(string $companyId, ?string $lookId, string $url): ?array
    {
        return $this->choice($lookId, $this->ofCustomer($companyId)?->name, $url);
    }

    /** @return Choice|null */
    private function choice(?string $lookId, ?string $follows, string $url): ?array
    {
        $options = array_values(DocumentLook::query()->orderBy('name')->get(['id', 'name'])->map(fn (DocumentLook $l): array => ['value' => $l->id, 'text' => $l->name])->all());

        return $options === [] ? null : ['value' => in_array($lookId, array_column($options, 'value'), true) ? (string) $lookId : '', 'options' => $options, 'follows' => $follows, 'url' => $url];
    }
}
