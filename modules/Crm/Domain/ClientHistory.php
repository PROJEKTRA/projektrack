<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Domain;

use App\Models\ApiToken;
use App\Models\User;
use App\Modules\TenantModules;
use Modules\Crm\Contracts\ClientEvent;
use Modules\Crm\Contracts\ClientEvents;

/** Everything that happened with a client, from all modules in one list (S-1834). */
final readonly class ClientHistory
{
    public const int PER_PAGE = 50;

    public function __construct(private TenantModules $modules) {}

    /**
     * @return array{data: list<array{day: string, kind: string, text: string, args: array<string, string|int>, href: string, file: bool, amount_minor: int|null, currency: string|null}>, page: int, pages: int, kinds: list<string>, years: list<string>}
     */
    public function page(string $companyId, User $user, ?string $kind, ?string $year, int $page): array
    {
        $kinds = [];
        $all = [];
        /** @var iterable<ClientEvents> $sources */
        $sources = app()->tagged(ClientEvents::TAG);
        foreach ($sources as $source) {
            $module = $source->module();
            if (! $this->modules->isEnabled($module) || ($user->currentAccessToken() instanceof ApiToken && ! $user->tokenCan("{$module}:read"))) {
                continue;
            }
            $events = $source->of($companyId, $user);
            if ($events === null) {
                continue;
            }
            $kinds[] = $module;
            if ($kind === null || $kind === $module) {
                foreach ($events as $event) {
                    $all[] = [$module, $event];
                }
            }
        }
        $years = array_keys(array_flip(array_map(fn (array $e): string => substr($e[1]->day, 0, 4), $all)));
        if ($year !== null) {
            // Also when the chosen kind has nothing in it: a filter that is on is seen.
            $years = array_values(array_unique([...$years, (int) $year]));
            $all = array_values(array_filter($all, fn (array $e): bool => str_starts_with($e[1]->day, "{$year}-")));
        }
        rsort($years);
        usort($all, fn (array $a, array $b): int => [$b[1]->day, $b[1]->order, $b[1]->to] <=> [$a[1]->day, $a[1]->order, $a[1]->to]);
        $pages = max(1, (int) ceil(count($all) / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        sort($kinds);

        return [
            'data' => array_map(fn (array $e): array => self::row($e[0], $e[1]), array_slice($all, ($page - 1) * self::PER_PAGE, self::PER_PAGE)),
            'page' => $page, 'pages' => $pages, 'kinds' => $kinds, 'years' => array_map(strval(...), $years),
        ];
    }

    /** @return array{day: string, kind: string, text: string, args: array<string, string|int>, href: string, file: bool, amount_minor: int|null, currency: string|null} */
    private static function row(string $module, ClientEvent $e): array
    {
        return ['day' => $e->day, 'kind' => $module, 'text' => $e->text, 'args' => $e->args, 'href' => route($e->route, $e->to, absolute: false), 'file' => $e->file, 'amount_minor' => $e->minor, 'currency' => $e->currency];
    }
}
