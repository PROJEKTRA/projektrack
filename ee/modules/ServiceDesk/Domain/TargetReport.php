<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\ProjectDirectory;

/**
 * How many targets were met, by customer and contract (S-1907). It reads the clocks and counts no time itself. A target
 * belongs to the day it was decided: when it was met, or when its time ran out. One that still runs belongs to none.
 * Never by person.
 *
 * @phpstan-type Figure array{met: int, due: int, late: int, percent: float|null}
 * @phpstan-type Row array{company_id: string, company: string, contract_id: string|null, contract: string|null, reply: Figure, solve: Figure, median_reply_minutes: int|null}
 * @phpstan-type Late array{id: string, number: string, subject: string, target_minutes: int, used_minutes: int, late_minutes: int, missed_at: string, ended_at: string|null, pauses: list<array{why: string, status: string|null, from: string, to: string|null}>}
 */
final readonly class TargetReport
{
    public const string PERMISSION = 'servicedesk.reports.view';

    /** Of fewer targets a percentage says more than is known. */
    public const int FEW = 10;

    /** The latest late requests that are listed. */
    public const int LISTED = 200;

    public function __construct(private RequestReader $reader, private Clocks $clocks, private CompanyDirectory $companies, private ProjectDirectory $projects, private TenantContext $tenant) {}

    /** @return list<Row> of the requests the person sees */
    public function rows(User $user, string $from, string $to): array
    {
        $met = $late = $replies = $places = [];
        $this->decided($user, $from, $to)->chunkById(1000, function (Collection $clocks) use (&$met, &$late, &$replies, &$places): void {
            $requests = ServiceRequest::query()->whereIn('id', $clocks->pluck('service_request_id')->unique())->get(['id', 'company_id', 'contract_id'])->keyBy('id');
            $first = ServiceMessage::query()->whereIn('service_request_id', $requests->modelKeys())->where('side', 'staff')->whereNull('rule')->groupBy('service_request_id')->selectRaw('service_request_id, min(written_at) as first_at')->toBase()->pluck('first_at', 'service_request_id');
            foreach ($clocks as $clock) {
                // Solving ends the time for the first reply too: without a reply in it that is none in time, and no time to a reply.
                $answer = $first[$clock->service_request_id] ?? null;
                $replied = $clock->kind === 'reply' && $clock->ended_at !== null && is_string($answer) && ServiceTime::whole(CarbonImmutable::parse($answer, 'UTC')) <= $clock->ended_at;
                if ($clock->kind === 'reply' && ! $replied && $clock->missed() === null) {
                    continue;
                }
                $request = $requests[$clock->service_request_id];
                $key = "{$request->company_id}|{$request->contract_id}";
                $places[$key] = [$request->company_id, $request->contract_id];
                $clock->missed() === null
                    ? $met[$key][$clock->kind] = ($met[$key][$clock->kind] ?? 0) + 1
                    : $late[$key][$clock->kind] = ($late[$key][$clock->kind] ?? 0) + 1;
                if ($replied) {
                    $replies[$key][] = $clock->used_minutes;
                }
            }
        });
        $names = $this->companies->names(array_values(array_unique(array_column($places, 0))));
        $contracts = $this->projects->contracts(array_values(array_unique(array_filter(array_column($places, 1)))));
        $rows = [];
        foreach ($places as $key => [$company, $contract]) {
            $rows[] = [
                'company_id' => $company, 'company' => $names[$company] ?? '', 'contract_id' => $contract, 'contract' => $contract === null ? null : $contracts[$contract]['number'] ?? null,
                'reply' => self::figure($met[$key]['reply'] ?? 0, $late[$key]['reply'] ?? 0), 'solve' => self::figure($met[$key]['solve'] ?? 0, $late[$key]['solve'] ?? 0),
                'median_reply_minutes' => self::median($replies[$key] ?? []),
            ];
        }
        usort($rows, fn (array $a, array $b): int => [mb_strtolower($a['company']), $a['contract'] ?? ''] <=> [mb_strtolower($b['company']), $b['contract'] ?? '']);

        return $rows;
    }

    /** @return list<Late> the latest first */
    public function late(User $user, string $from, string $to, string $companyId, ?string $contractId, string $kind): array
    {
        $found = $this->decided($user, $from, $to)->where('kind', $kind)->where(fn (Builder $q) => $q->whereNotNull('missed_at')->orWhereNull('ended_at'))
            ->whereIn('service_request_id', ServiceRequest::query()->where('company_id', $companyId)->where('contract_id', $contractId)->select('id'))
            ->orderByRaw('coalesce(missed_at, due_at) desc')->orderByDesc('id')->limit(self::LISTED)->get();
        $requests = ServiceRequest::query()->whereIn('id', $found->pluck('service_request_id'))->get()->keyBy('id');
        $stops = $this->clocks->stops($found);

        return array_values($found->map(function (ServiceClock $clock) use ($requests, $stops): array {
            $request = $requests[$clock->service_request_id];
            $used = $this->clocks->usedNow($clock);

            return [
                'id' => $request->id, 'number' => $request->label(), 'subject' => $request->subject, 'target_minutes' => (int) $clock->target_minutes, 'used_minutes' => $used, 'late_minutes' => max(0, $used - (int) $clock->target_minutes),
                'missed_at' => (string) $clock->missed()?->toIso8601String(), 'ended_at' => $clock->ended_at?->toIso8601String(), 'pauses' => $stops[$clock->id] ?? [],
            ];
        })->all());
    }

    /** Whether any request of those the person sees ever had a target. */
    public function any(User $user): bool
    {
        return $this->clocks($user)->exists();
    }

    /** @return array{0: string, 1: string} the month of today in the time zone of the company */
    public function month(): array
    {
        $today = CarbonImmutable::now($this->tenant->current()->timezone);

        return [$today->startOfMonth()->toDateString(), $today->endOfMonth()->toDateString()];
    }

    /** @return Builder<ServiceClock> */
    private function clocks(User $user): Builder
    {
        return ServiceClock::query()->whereIn('kind', ServiceClock::KINDS)->whereNotNull('target_minutes')->whereIn('service_request_id', $this->reader->seen($user)->select('id'));
    }

    /** @return Builder<ServiceClock> met or missed on one of these days, both included, in the time zone of the company */
    private function decided(User $user, string $from, string $to): Builder
    {
        $zone = $this->tenant->current()->timezone;
        [$start, $end] = [CarbonImmutable::parse($from, $zone)->utc(), CarbonImmutable::parse($to, $zone)->addDay()->utc()];

        return $this->clocks($user)->where(fn (Builder $any) => $any
            ->where(fn (Builder $q) => $q->where('missed_at', '>=', $start)->where('missed_at', '<', $end))
            ->orWhere(fn (Builder $q) => $q->whereNull('missed_at')->where('ended_at', '>=', $start)->where('ended_at', '<', $end))
            // Ran out, and the scheduler has not come by yet: as ServiceClock::missed() says.
            ->orWhere(fn (Builder $q) => $q->whereNull('missed_at')->whereNull('ended_at')->where('due_at', '>=', $start)->where('due_at', '<', $end->min(ServiceTime::whole(now())))));
    }

    /** @return Figure */
    private static function figure(int $met, int $late): array
    {
        $due = $met + $late;
        // Tenths of a percent, half up. With one late it is never all of them.
        $tenths = $due < self::FEW ? null : min(intdiv(2000 * $met + $due, 2 * $due), $late === 0 ? 1000 : 999);

        return ['met' => $met, 'due' => $due, 'late' => $late, 'percent' => $tenths === null ? null : $tenths / 10];
    }

    /** @param list<int> $minutes */
    private static function median(array $minutes): ?int
    {
        if ($minutes === []) {
            return null;
        }
        sort($minutes);
        $middle = intdiv(count($minutes), 2);

        // Of two in the middle the half between them, half a minute up.
        return count($minutes) % 2 === 1 ? $minutes[$middle] : intdiv($minutes[$middle - 1] + $minutes[$middle] + 1, 2);
    }
}
