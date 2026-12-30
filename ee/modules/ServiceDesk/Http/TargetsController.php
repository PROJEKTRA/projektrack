<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Http;

use App\Http\Controllers\Controller;
use App\I18n\Formats;
use App\Models\User;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\ServiceDesk\Domain\Clocks;
use Modules\ServiceDesk\Domain\Hours;
use Modules\ServiceDesk\Domain\RequestTypes;
use Modules\ServiceDesk\Domain\ServiceHours;
use Modules\ServiceDesk\Domain\Targets;
use Modules\ServiceDesk\Domain\TargetSet;
use Modules\Work\Contracts\Tasks;

/** When the service works and within what time it answers and solves (S-1899). */
class TargetsController extends Controller
{
    public const string MANAGE = 'servicedesk.sla.manage';

    /** Spans of one day. */
    private const int SPANS = 6;

    /** Own days of one list of hours. */
    private const int DAYS = 200;

    /** A year around the clock. */
    private const int LONGEST = 525600;

    private const int DAY = 1440;

    public function index(Request $request, Hours $hours, CompanyDirectory $companies, ProjectDirectory $projects, Formats $formats, TenantContext $tenant): Response
    {
        $user = $this->currentUser($request);
        $regions = $hours->holidays() === null ? [] : $hours->regions();

        return Inertia::render('ServiceDesk::Targets', [
            'hours' => self::hours(), 'targets' => self::sets($companies, $projects), 'priorities' => Tasks::PRIORITIES,
            'holidays' => $regions !== [], 'regions' => array_map(fn (string $r): array => ['value' => $r, 'label' => __("absences:region.{$r}")], $regions),
            'timezones' => $formats->timezones(), 'timezone' => $tenant->current()->timezone,
            'companies' => array_map(fn (array $c): array => ['id' => $c['id'], 'name' => $c['name']], $companies->choices()),
            'contracts' => self::contracts($companies, $projects),
            'may' => ['settings' => $user->can('servicedesk.portal.manage'), 'types' => $user->can(RequestTypes::PERMISSION), 'requests' => $user->can('servicedesk.view_queues')],
        ]);
    }

    public function storeHours(Request $request, Hours $hours, Clocks $clocks): RedirectResponse
    {
        self::savedHours($request, null, $hours, $clocks, $this->currentUser($request));

        return $this->done();
    }

    public function updateHours(Request $request, string $service, Hours $hours, Clocks $clocks): RedirectResponse
    {
        self::savedHours($request, $service, $hours, $clocks, $this->currentUser($request));

        return $this->done();
    }

    public function destroyHours(Request $request, string $service, Hours $hours): RedirectResponse
    {
        $hours->delete(ServiceHours::query()->findOrFail($service), $this->currentUser($request));

        return $this->done();
    }

    public function store(Request $request, Targets $targets, Hours $hours, CompanyDirectory $companies, ProjectDirectory $projects): RedirectResponse
    {
        self::saved($request, null, $targets, $hours, $companies, $projects, $this->currentUser($request));

        return $this->done();
    }

    public function update(Request $request, string $set, Targets $targets, Hours $hours, CompanyDirectory $companies, ProjectDirectory $projects): RedirectResponse
    {
        self::saved($request, $set, $targets, $hours, $companies, $projects, $this->currentUser($request));

        return $this->done();
    }

    public function destroy(Request $request, string $set, Targets $targets): RedirectResponse
    {
        $targets->delete(TargetSet::query()->findOrFail($set), $this->currentUser($request));

        return $this->done();
    }

    /** @return list<array<string, mixed>> */
    public static function hours(): array
    {
        return array_values(ServiceHours::query()->orderBy('name')->get()->map(self::hoursRow(...))->all());
    }

    /** @return array<string, mixed> times by the clock of its time zone; 00:00 as an end is midnight */
    public static function hoursRow(ServiceHours $hours): array
    {
        return [
            ...$hours->only(['id', 'name', 'timezone', 'region', 'company_days']), 'week' => array_map(self::shown(...), $hours->week),
            'days' => array_map(fn (array $d): array => ['date' => $d['date'], 'name' => $d['name'], 'spans' => self::shown($d['spans'])], $hours->days),
        ];
    }

    /** @return list<array<string, mixed>> that for all first, then by name */
    public static function sets(CompanyDirectory $companies, ProjectDirectory $projects): array
    {
        $sets = TargetSet::query()->get();
        $ids = ['company' => [], 'contract' => []];
        foreach ($sets as $set) {
            [$for, $id] = self::scope($set);
            $ids[$for][] = (string) $id;
        }
        $names = ['company' => $companies->names($ids['company']), 'contract' => array_column($ids['contract'] === [] ? [] : $projects->contracts($ids['contract']), 'number', 'id')];
        $rows = array_map(fn (TargetSet $s): array => self::row($s, $names), array_values($sets->all()));
        usort($rows, fn (array $a, array $b): int => [array_search($a['for'], Targets::SCOPES, true), $a['name']] <=> [array_search($b['for'], Targets::SCOPES, true), $b['name']]);

        return $rows;
    }

    /**
     * @param  array<string, array<string, string>>  $names
     * @return array{id: string, for: string, for_id: string|null, name: string|null, service_hours_id: string, targets: array<string, array{reply: int|null, solve: int|null}>, warn_percent: int, nobody_minutes: int|null}
     */
    private static function row(TargetSet $set, array $names): array
    {
        [$for, $id] = self::scope($set);

        return ['id' => $set->id, 'for' => $for, 'for_id' => $id, 'name' => $id === null ? null : $names[$for][$id] ?? null, 'service_hours_id' => $set->service_hours_id, 'targets' => $set->targets, 'warn_percent' => $set->warn_percent, 'nobody_minutes' => $set->nobody_minutes];
    }

    /** @return array{0: string, 1: string|null} whom a set is for */
    private static function scope(TargetSet $set): array
    {
        $parts = explode(':', $set->scope);

        return [$parts[0], $parts[1] ?? null];
    }

    /** @return list<array{id: string, name: string}> running contracts, each with its customer */
    private static function contracts(CompanyDirectory $companies, ProjectDirectory $projects): array
    {
        $contracts = array_values(array_filter($projects->contracts(), fn (array $c): bool => $c['active']));
        $names = $companies->names(array_values(array_unique(array_column($contracts, 'company_id'))));

        return array_map(fn (array $c): array => ['id' => $c['id'], 'name' => trim("{$c['number']} ".($names[$c['company_id']] ?? ''))], $contracts);
    }

    public static function savedHours(Request $request, ?string $id, Hours $hours, Clocks $clocks, User $user): ServiceHours
    {
        $model = $id === null ? null : ServiceHours::query()->findOrFail($id);
        $time = ['required', 'string', 'regex:/^(?:[01]\d|2[0-3]):[0-5]\d$|^24:00$/'];
        $request->validate([
            'name' => ['required', 'string', 'max:80'], 'timezone' => ['required', 'string', 'timezone:all'], 'company_days' => ['required', 'boolean'],
            // A region that was chosen stays while the module with the holidays is off.
            'region' => ['required', 'string', Rule::in([...$hours->regions(), ...($model === null ? [] : [$model->region])])],
            'week' => ['required', 'list', 'size:7'], 'week.*' => ['present', 'list', 'max:'.self::SPANS], 'week.*.*.from' => $time, 'week.*.*.to' => $time,
            'days' => ['present', 'list', 'max:'.self::DAYS], 'days.*.date' => ['required', 'date_format:Y-m-d', 'distinct'], 'days.*.name' => ['required', 'string', 'max:120'],
            'days.*.spans' => ['present', 'list', 'max:'.self::SPANS], 'days.*.spans.*.from' => $time, 'days.*.spans.*.to' => $time,
        ]);
        $week = [];
        foreach (range(0, 6) as $i) {
            $week[] = self::spans($request, "week.{$i}");
        }
        if (array_filter($week) === []) {
            throw ValidationException::withMessages(['week' => __('servicedesk:errors.no_hours')]);
        }
        $days = [];
        foreach (array_keys($request->array('days')) as $i) {
            $days[] = ['date' => $request->string("days.{$i}.date")->toString(), 'name' => $request->string("days.{$i}.name")->trim()->toString(), 'spans' => self::spans($request, "days.{$i}.spans")];
        }
        usort($days, fn (array $a, array $b): int => $a['date'] <=> $b['date']);

        $values = [
            'name' => $request->string('name')->trim()->toString(), 'timezone' => $request->string('timezone')->toString(), 'region' => $request->string('region')->toString(), 'company_days' => $request->boolean('company_days'),
            'week' => $week, 'days' => $days,
        ];

        return DB::transaction(function () use ($hours, $clocks, $id, $values, $user): ServiceHours {
            // Read here: a second try after a conflict starts from what is stored.
            $model = $id === null ? null : ServiceHours::query()->lockForUpdate()->findOrFail($id);
            $before = $model === null ? null : $hours->time($model);
            $saved = $hours->save($model, $values, $user);
            if ($before !== null) {
                $clocks->hoursChanged($saved, $before);
            }

            return $saved;
        }, 3);
    }

    public static function saved(Request $request, ?string $id, Targets $targets, Hours $hours, CompanyDirectory $companies, ProjectDirectory $projects, User $user): TargetSet
    {
        $set = $id === null ? null : TargetSet::query()->findOrFail($id);
        $for = $request->input('for');
        $known = match ($for) {
            'company' => array_column($companies->choices(), 'id'),
            'contract' => array_keys($projects->contracts()),
            default => [],
        };
        $time = ['nullable', 'integer', 'between:1,'.self::LONGEST];
        $rules = ['service_hours_id' => ['required', 'string', Rule::in(Lists::strings(ServiceHours::query()->pluck('id')))], 'targets' => ['required', 'array:'.implode(',', Tasks::PRIORITIES)], 'targets.*.reply' => $time, 'targets.*.solve' => $time, 'warn_percent' => ['required', 'integer', 'between:10,99'], 'nobody_minutes' => $time];
        // Whom a set is for is chosen once.
        $request->validate([...$rules, ...($set === null ? ['for' => ['required', Rule::in(Targets::SCOPES)], 'for_id' => $for === 'all' ? ['nullable'] : ['required', 'string', Rule::in($known)]] : [])]);
        $given = [];
        foreach (Tasks::PRIORITIES as $priority) {
            $minutes = fn (string $kind): ?int => $request->filled("targets.{$priority}.{$kind}") ? $request->integer("targets.{$priority}.{$kind}") : null;
            $given[$priority] = ['reply' => $minutes('reply'), 'solve' => $minutes('solve')];
        }

        $time = $hours->time(ServiceHours::query()->findOrFail($request->string('service_hours_id')->toString()));
        foreach ($given as $priority => $kinds) {
            foreach ($kinds as $kind => $minutes) {
                if ($minutes !== null && $time->due(now(), $minutes) === null) {
                    throw ValidationException::withMessages(["targets.{$priority}.{$kind}" => __('servicedesk:errors.target_never')]);
                }
            }
        }

        if ($request->filled('nobody_minutes') && $time->due(now(), $request->integer('nobody_minutes')) === null) {
            throw ValidationException::withMessages(['nobody_minutes' => __('servicedesk:errors.target_never')]);
        }

        return $targets->save($set, [
            'scope' => $set->scope ?? ($for === 'all' ? 'all' : $request->string('for')->toString().':'.$request->string('for_id')->toString()),
            'service_hours_id' => $request->string('service_hours_id')->toString(), 'targets' => $given, 'warn_percent' => $request->integer('warn_percent'), 'nobody_minutes' => $request->filled('nobody_minutes') ? $request->integer('nobody_minutes') : null,
        ], $user);
    }

    /**
     * @return list<array{0: int, 1: int}> in order
     *
     * @throws ValidationException when they overlap or end before they start
     */
    private static function spans(Request $request, string $field): array
    {
        $spans = [];
        foreach (array_keys($request->array($field)) as $i) {
            $to = self::minute($request->string("{$field}.{$i}.to")->toString());
            $spans[] = [self::minute($request->string("{$field}.{$i}.from")->toString()), $to === 0 ? self::DAY : $to];
        }
        sort($spans);
        $end = 0;
        foreach ($spans as [$from, $to]) {
            if ($from < $end || $to <= $from) {
                throw ValidationException::withMessages([$field => __('servicedesk:errors.spans')]);
            }
            $end = $to;
        }

        return $spans;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $spans
     * @return list<array{from: string, to: string}>
     */
    private static function shown(array $spans): array
    {
        return array_map(fn (array $s): array => ['from' => self::clock($s[0]), 'to' => self::clock($s[1])], $spans);
    }

    private static function minute(string $clock): int
    {
        return (int) substr($clock, 0, 2) * 60 + (int) substr($clock, 3, 2);
    }

    private static function clock(int $minute): string
    {
        return sprintf('%02d:%02d', intdiv($minute, 60) % 24, $minute % 60);
    }

    private function done(): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.saved')]);

        return to_route('service_desk.settings.targets.index');
    }
}
