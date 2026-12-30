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

/**
 * How satisfied customers are, by month, customer and kind of request (S-2005). A question belongs to the month in which
 * its request was closed. Never by person.
 *
 * @phpstan-type Figure array{satisfied: int, answers: int, questions: int, percent: int|null}
 * @phpstan-type Row array{id: string, name: string, satisfied: int, answers: int, questions: int, percent: int|null}
 * @phpstan-type Answer array{id: string, number: string, company: string, kind: string|null, closed_at: string, score: int, comment: string|null}
 * @phpstan-type Cell array{month: string, company_id: string, kind_id: string, satisfied: int, answers: int, questions: int}
 */
final readonly class RatingReport
{
    public const string PERMISSION = 'servicedesk.reports.view';

    /** From this answer on somebody is satisfied. */
    public const int SATISFIED = 4;

    /** Of fewer answers a percentage says more than is known. */
    public const int FEW = 10;

    /** The answers that are listed at most. */
    public const int LISTED = 200;

    public function __construct(private RequestReader $reader, private CompanyDirectory $companies, private Desk $desk, private TenantContext $tenant) {}

    /**
     * @param  string|null  $companyId  only this customer
     * @param  string|null  $kindId  only this kind of request
     * @return array{total: Figure, months: list<Row>, customers: list<Row>, kinds: list<Row>, answers: list<Answer>}
     */
    public function of(User $user, string $from, string $to, ?string $companyId = null, ?string $kindId = null): array
    {
        $cells = $this->cells($user, $from, $to, $companyId, $kindId);
        [$companies, $kinds] = $this->names($cells);
        $sort = function (array $rows): array {
            usort($rows, fn (array $a, array $b): int => mb_strtolower($a['name']) <=> mb_strtolower($b['name']));

            return $rows;
        };

        return [
            'total' => self::figure($cells), 'months' => $sort(self::rows($cells, 'month')),
            'customers' => $sort(self::rows($cells, 'company_id', $companies)), 'kinds' => $sort(self::rows($cells, 'kind_id', $kinds)),
            'answers' => $this->answers($user, $from, $to, $companyId, $kindId),
        ];
    }

    /** @return list<array{month: string, company: string, kind: string, satisfied: int, answers: int, questions: int, percent: int|null}> for the file: one row for each month, customer and kind */
    public function lines(User $user, string $from, string $to, ?string $companyId = null, ?string $kindId = null): array
    {
        $cells = $this->cells($user, $from, $to, $companyId, $kindId);
        [$companies, $kinds] = $this->names($cells);
        $lines = array_map(fn (array $c): array => ['month' => $c['month'], 'company' => $companies[$c['company_id']] ?? '', 'kind' => $kinds[$c['kind_id']] ?? '', ...self::figure([$c])], $cells);
        usort($lines, fn (array $a, array $b): int => [$a['month'], mb_strtolower($a['company']), mb_strtolower($a['kind'])] <=> [$b['month'], mb_strtolower($b['company']), mb_strtolower($b['kind'])]);

        return $lines;
    }

    /** Whether anybody was ever asked about a request the person sees. */
    public function any(User $user): bool
    {
        return $this->asked($user)->exists();
    }

    /** @return array{0: string, 1: string} the month of today in the time zone of the company */
    public function month(): array
    {
        $today = CarbonImmutable::now($this->tenant->current()->timezone);

        return [$today->startOfMonth()->toDateString(), $today->endOfMonth()->toDateString()];
    }

    /** Whole percent, half up. With one who is not satisfied it is never 100, and with one who is never 0. */
    public static function percent(int $satisfied, int $answers): ?int
    {
        if ($answers < self::FEW) {
            return null;
        }
        $percent = intdiv(200 * $satisfied + $answers, 2 * $answers);

        return match ($satisfied) {
            0 => 0,
            $answers => 100,
            default => max(1, min(99, $percent)),
        };
    }

    /** @return list<Cell> */
    private function cells(User $user, string $from, string $to, ?string $companyId, ?string $kindId): array
    {
        $zone = $this->tenant->current()->timezone;
        $cells = [];
        $this->closed($user, $from, $to, $companyId, $kindId)->chunkById(1000, function (Collection $ratings) use (&$cells, $zone): void {
            /** @var Collection<int, ServiceRating> $ratings */
            $requests = ServiceRequest::query()->whereIn('id', $ratings->pluck('service_request_id')->unique())->get(['id', 'company_id', 'request_type_id'])->keyBy('id');
            foreach ($ratings as $rating) {
                $request = $requests[$rating->service_request_id];
                $month = $rating->closed_at->toImmutable()->setTimezone($zone)->format('Y-m');
                $key = "{$month}|{$request->company_id}|{$request->request_type_id}";
                $cells[$key] ??= ['month' => $month, 'company_id' => $request->company_id, 'kind_id' => (string) $request->request_type_id, 'satisfied' => 0, 'answers' => 0, 'questions' => 0];
                $cells[$key]['questions']++;
                $cells[$key]['answers'] += $rating->score === null ? 0 : 1;
                $cells[$key]['satisfied'] += $rating->score !== null && $rating->score >= self::SATISFIED ? 1 : 0;
            }
        });

        return array_values($cells);
    }

    /** @return list<Answer> who is least satisfied first, then the latest */
    private function answers(User $user, string $from, string $to, ?string $companyId, ?string $kindId): array
    {
        $found = $this->closed($user, $from, $to, $companyId, $kindId)->whereNotNull('score')->orderBy('score')->orderByDesc('closed_at')->orderByDesc('id')->limit(self::LISTED)->get();
        $requests = ServiceRequest::query()->whereIn('id', $found->pluck('service_request_id'))->get()->keyBy('id');
        $companies = $this->companies->names(array_values($requests->map(fn (ServiceRequest $r): string => $r->company_id)->unique()->all()));
        $kinds = RequestType::query()->whereIn('id', $requests->pluck('request_type_id')->filter())->get()->keyBy('id');

        return array_values($found->map(function (ServiceRating $r) use ($requests, $companies, $kinds): array {
            $request = $requests[$r->service_request_id];
            $kind = $kinds->get((string) $request->request_type_id);

            // The title can name a person, so the number leads there.
            return ['id' => $request->id, 'number' => $request->label(), 'company' => $companies[$request->company_id] ?? '', 'kind' => $kind === null ? null : $this->desk->text($kind->name), 'closed_at' => $r->closed_at->toIso8601String(), 'score' => (int) $r->score, 'comment' => $r->comment];
        })->all());
    }

    /**
     * @param  list<Cell>  $cells
     * @return array{0: array<string, string>, 1: array<string, string>} names of the customers and of the kinds
     */
    private function names(array $cells): array
    {
        $kinds = ['' => (string) __('servicedesk:satisfaction.no_kind')];
        foreach (RequestType::query()->whereIn('id', array_unique(array_column($cells, 'kind_id')))->get() as $kind) {
            $kinds[$kind->id] = $this->desk->text($kind->name);
        }

        return [$this->companies->names(array_values(array_unique(array_column($cells, 'company_id')))), $kinds];
    }

    /**
     * @param  list<Cell>  $cells
     * @param  'month'|'company_id'|'kind_id'  $by
     * @param  array<string, string>|null  $names  null when the value names itself
     * @return list<Row>
     */
    private static function rows(array $cells, string $by, ?array $names = null): array
    {
        $groups = [];
        foreach ($cells as $cell) {
            $groups[$cell[$by]][] = $cell;
        }
        $rows = [];
        foreach ($groups as $id => $of) {
            $rows[] = ['id' => (string) $id, 'name' => $names === null ? (string) $id : $names[$id] ?? '', ...self::figure($of)];
        }

        return $rows;
    }

    /**
     * @param  list<Cell>  $cells
     * @return Figure
     */
    private static function figure(array $cells): array
    {
        [$satisfied, $answers] = [array_sum(array_column($cells, 'satisfied')), array_sum(array_column($cells, 'answers'))];

        return ['satisfied' => $satisfied, 'answers' => $answers, 'questions' => array_sum(array_column($cells, 'questions')), 'percent' => self::percent($satisfied, $answers)];
    }

    /** @return Builder<ServiceRating> questions that went out about requests the person sees */
    private function asked(User $user, ?string $companyId = null, ?string $kindId = null): Builder
    {
        $requests = $this->reader->seen($user)->when($companyId !== null, fn (Builder $q) => $q->where('company_id', $companyId))->when($kindId !== null, fn (Builder $q) => $q->where('request_type_id', $kindId));

        return ServiceRating::query()->whereNotNull('asked_at')->whereIn('service_request_id', $requests->select('id'))
            // A mail that did not arrive asked nobody, unless the question stood in the portal.
            ->where(fn (Builder $q) => $q->whereNotNull('user_id')->orWhereNotNull('score')->orWhereNull('service_mail_id')->orWhereNotIn('service_mail_id', ServiceMail::query()->where('kind', Ratings::KIND)->whereIn('status', ['failed', 'bounced'])->select('id')));
    }

    /** @return Builder<ServiceRating> closed on one of these days, both included, in the time zone of the company */
    private function closed(User $user, string $from, string $to, ?string $companyId, ?string $kindId): Builder
    {
        $zone = $this->tenant->current()->timezone;

        return $this->asked($user, $companyId, $kindId)->where('closed_at', '>=', CarbonImmutable::parse($from, $zone)->utc())->where('closed_at', '<', CarbonImmutable::parse($to, $zone)->addDay()->utc());
    }
}
