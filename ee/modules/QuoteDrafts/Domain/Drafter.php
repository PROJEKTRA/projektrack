<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\QuoteDrafts\Domain;

use App\Ai\Gateway;
use App\Authorization\Permissions;
use App\Models\User;
use App\Tenancy\TenantContext;
use Modules\Projects\Contracts\BookedTime;
use Modules\Quotes\Contracts\QuoteMaterial;
use Modules\Rates\Contracts\RoleRates;

/**
 * Asks for the lines and texts of a quote and takes only what fits the form.
 * A model never sets a price: those come from the rates of the company.
 *
 * @phpstan-type Line array{kind: string, job_role_id: string|null, description: string, quantity: string, unit: string, choice: string}
 */
final class Drafter
{
    private const int MAX_LINES = 60;

    public function __construct(private readonly Gateway $gateway, private readonly QuoteMaterial $quotes, private readonly RoleRates $rates, private readonly BookedTime $time, private readonly TenantContext $tenant, private readonly Permissions $permissions) {}

    /** @return array{request: string, intro: string, closing: string, lines: list<Line>} */
    public function draft(string $quoteId, string $wanted, ?string $pastId, User $user): array
    {
        $about = $this->quotes->about($quoteId) ?? abort(404);
        $past = $pastId === null ? null : ($this->quotes->content($pastId) ?? abort(404));
        $roles = array_column(array_filter($this->rates->roles($this->tenant->current()->base_currency, now()->toDateString()), fn (array $r): bool => ! $r['retired']), 'id', 'name');
        $texts = "Title of the quote: {$about['title']}\n".($wanted === '' ? '' : "Request:\n{$wanted}\n");
        $hours = '';
        if ($past !== null) {
            $texts .= "A similar quote, \"{$past['title']}\":\n";
            foreach ($past['lines'] as $line) {
                $texts .= "- {$line['kind']}: {$line['description']}\n";
                $hours .= "- {$line['description']}: {$line['quantity']} {$line['unit']}\n";
            }
            $booked = $past['project_id'] === null || ! $this->permissions->allows($user, 'projects.budget.view', $past['project_id']) ? 0 : ($this->time->minutesByProject([$past['project_id']])[$past['project_id']] ?? 0);
            $hours = "Quantities of the similar quote:\n{$hours}".($booked === 0 ? '' : 'Hours really booked on its project: '.intdiv($booked + 30, 60)."\n");
        }
        $answer = $this->gateway->ask($user, 'quote_drafts.draft', ['texts' => $texts, 'customers' => "Customer: {$about['company']}", 'hours' => $hours],
            'Roles that work by the hour: '.($roles === [] ? 'none' : implode(', ', array_keys($roles))).".\n".
            'JSON object with "intro" (text before the lines), "closing" (text after them, without prices) and "lines": a list of objects with "kind" ("hours", "fixed", "material" or "license"), "role" (one of the roles for hours, else null), "description" (at most 300 characters), "quantity" (a number), "unit" ("hour", "day", "piece" or "flat") and "optional" (true or false). No prices anywhere.',
            $about['locale'], array_values(array_filter([$about['company'], $past['company'] ?? ''], fn (string $n): bool => $n !== '')));
        $text = fn (mixed $value, int $limit): string => is_string($value) ? mb_substr(trim($value), 0, $limit) : '';
        $lines = [];
        foreach (is_array($answer->fields['lines'] ?? null) ? $answer->fields['lines'] : [] as $line) {
            $line = is_array($line) ? $this->line($line, $roles) : null;
            if ($line !== null && count($lines) < self::MAX_LINES) {
                $lines[] = $line;
            }
        }

        return ['request' => $answer->request, 'intro' => $text($answer->fields['intro'] ?? null, 5000), 'closing' => $text($answer->fields['closing'] ?? null, 5000), 'lines' => $lines];
    }

    /**
     * @param  array<array-key, mixed>  $given
     * @param  array<string, string>  $roles
     * @return Line|null
     */
    private function line(array $given, array $roles): ?array
    {
        $description = is_string($given['description'] ?? null) ? mb_substr(trim($given['description']), 0, 500) : '';
        $quantity = is_int($given['quantity'] ?? null) || is_float($given['quantity'] ?? null) || (is_string($given['quantity'] ?? null) && is_numeric($given['quantity'])) ? round((float) $given['quantity'], 2) : 0.0;
        if ($description === '' || $quantity <= 0 || $quantity > 100000) {
            return null;
        }
        $kind = in_array($given['kind'] ?? null, ['hours', 'fixed', 'material', 'license'], true) ? $given['kind'] : 'fixed';
        $role = is_string($given['role'] ?? null) ? $given['role'] : '';

        return [
            'kind' => $kind, 'job_role_id' => $kind === 'hours' ? $roles[$role] ?? null : null, 'description' => $description, 'quantity' => (string) $quantity,
            'unit' => $kind === 'hours' ? 'hour' : (in_array($given['unit'] ?? null, ['hour', 'day', 'piece', 'flat'], true) ? $given['unit'] : 'piece'),
            'choice' => ($given['optional'] ?? false) === true ? 'optional' : 'included',
        ];
    }
}
