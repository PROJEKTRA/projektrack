<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use App\Automation\Done;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Quotes\Contracts\DraftsQuotes;

/** The step that prepares a quote (S-1892). A draft only: a person checks and sends it. */
final readonly class QuoteStep
{
    public function __construct(private TenantModules $modules) {}

    public function offered(User $user): bool
    {
        return $this->modules->isEnabled('quotes') && $this->modules->isEnabled('crm') && $user->can('quotes.create');
    }

    /** @return list<array{value: string, text: string, currency: string}> */
    public function customers(User $user): array
    {
        return $this->offered($user) ? StepPrice::customers() : [];
    }

    public function take(string $customer, string $title, string $line, string $quantity, string $price, User $as, bool $trial): Done
    {
        if (! $this->modules->isEnabled('quotes')) {
            throw ValidationException::withMessages(['do' => __('automation_pro:errors.quotes_off')]);
        }
        abort_unless($this->offered($as), 403);
        $companies = app(CompanyDirectory::class);
        $name = $companies->names([$customer])[$customer] ?? null;
        if ($name === null || ! $companies->isActive($customer)) {
            throw ValidationException::withMessages(['customer' => __('automation:errors.choice')]);
        }
        $price = str_replace(',', '.', $price);
        if (preg_match('/^[1-9]\d{0,3}\z/', $quantity) !== 1) {
            throw ValidationException::withMessages(['price' => __('automation_pro:errors.price')]);
        }
        if (($problem = StepPrice::problem($customer, $price)) !== null) {
            throw ValidationException::withMessages(['price' => $problem]);
        }
        if (! $trial) {
            // Words of others may be longer than a quote holds.
            app(DraftsQuotes::class)->draft($customer, mb_substr($title, 0, 191), [['description' => mb_substr($line, 0, 500), 'quantity' => $quantity, 'unit' => 'piece', 'unit_price' => $price]], $as);
        }

        return new Done((string) __('automation_pro:did.quote', ['name' => $name, 'title' => $title]));
    }
}
