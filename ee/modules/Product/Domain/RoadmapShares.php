<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Audit\AuditLog;
use App\I18n\Formats;
use App\I18n\RegionalFormat;
use App\I18n\Strings;
use App\Models\SharedLink;
use App\Models\User;
use App\SharedLinks\SharedLinks;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A roadmap for somebody outside (S-1937). The page is written field by field from what was chosen, for the preview and
 * for the link alike, and only from entries that are marked; it never says that there are others.
 *
 * @phpstan-type Entry array{title: string, product?: string, goal?: string, state?: string, when?: string}
 * @phpstan-type Shown array{title: string, seller: string, locale: string, dir: string, columns: list<array{key: string, label: string, entries: list<Entry>}>, nothing: string}
 */
final class RoadmapShares
{
    public function __construct(private readonly SharedLinks $links, private readonly Strings $strings, private readonly TenantContext $context, private readonly Access $access, private readonly History $history, private readonly AuditLog $audit) {}

    /** @return Shown */
    public function page(RoadmapShare $share): array
    {
        $t = function (string $key, array $args = []) use ($share): string {
            /** @var array<string, string> $args */
            return $this->strings->get("product:{$key}", $args, $share->locale);
        };
        $name = Formats::defaultFor($share->locale);
        $format = new RegionalFormat($name, $this->context->current()->timezone, Formats::datePattern($name));
        $found = $this->marked($share->product_id)->orderBy('position')->orderBy('id')->get();
        $products = $share->products ? Product::query()->whereIn('id', $found->pluck('product_id'))->pluck('name', 'id') : collect();
        $goals = $share->goals ? Goal::query()->whereIn('id', $found->pluck('goal_id')->filter())->pluck('title', 'id') : collect();
        $columns = [];
        foreach (Initiative::HORIZONS as $horizon) {
            $entries = [];
            foreach ($found->where('horizon', $horizon) as $initiative) {
                $entries[] = array_filter([
                    'title' => $initiative->title,
                    'product' => $products->get($initiative->product_id),
                    'goal' => $goals->get((string) $initiative->goal_id),
                    'state' => $share->states ? $t("initiative.state.{$initiative->state}") : null,
                    'when' => self::when($initiative, $share->dates, $format, $t),
                ], is_string(...));
            }
            $columns[] = ['key' => $horizon, 'label' => $t("horizon.{$horizon}"), 'entries' => $entries];
        }

        return ['title' => $t('roadmap.title'), 'seller' => $this->context->current()->name, 'locale' => $share->locale, 'dir' => $this->strings->direction($share->locale), 'columns' => $columns, 'nothing' => $t('share.nothing')];
    }

    /**
     * @param  array{product_id: string|null, locale: string, dates: string, products: bool, goals: bool, states: bool}  $values
     * @return array{id: string, url: string, until: string} the address is shown once
     */
    public function create(array $values, ?string $recipient, int $days, ?string $password, User $actor): array
    {
        if ($this->marked($values['product_id'])->doesntExist()) {
            throw ValidationException::withMessages(['marked' => __('product:errors.none_marked')]);
        }

        return DB::transaction(function () use ($values, $recipient, $days, $password, $actor): array {
            $share = RoadmapShare::query()->create([...$values, 'actor_id' => $actor->id]);
            $made = $this->links->create($actor, RoadmapLink::TYPE, $share->id, $recipient, ['view'], $days, $password);

            return ['id' => $share->id, 'url' => route('shared.show', ['token' => $made['token']]), 'until' => $made['link']->expires_at->toDateString()];
        });
    }

    public function withdraw(RoadmapShare $share, User $actor): void
    {
        $this->links->revokeAllFor(RoadmapLink::TYPE, $share->id, $actor);
    }

    /** Says that an entry may be shown outside, or takes that back; every link follows at once. */
    public function mark(Initiative $initiative, bool $outside, User $actor): void
    {
        DB::transaction(function () use ($initiative, $outside, $actor): void {
            $initiative->outside = $outside;
            if ($initiative->isDirty('outside')) {
                $this->history->save('initiative', $initiative, ['outside'], $actor);
                $this->audit->record('product.outside_changed', $initiative, ['title' => $initiative->title, 'product' => Product::query()->findOrFail($initiative->product_id)->key, 'outside' => $outside ? 'yes' : 'no'], $actor);
            }
        });
    }

    /** @return list<array{id: string, product_id: string, title: string, horizon: string, outside: bool}> what can be marked, in the order of the roadmap */
    public function entries(?string $productId): array
    {
        return array_values($this->open($productId)->orderByRaw("case horizon when 'now' then 1 when 'next' then 2 else 3 end")->orderBy('position')->orderBy('id')->get()
            ->map(fn (Initiative $i): array => ['id' => $i->id, 'product_id' => $i->product_id, 'title' => $i->title, 'horizon' => $i->horizon, 'outside' => $i->outside])->all());
    }

    /** @return list<array{id: string, product: string|null, for: string|null, by: string, dates: string, products: bool, goals: bool, states: bool, until: string, ended: bool, visited: string|null}> links that were made, the last first */
    public function links(?string $productId): array
    {
        $shares = RoadmapShare::query()->when($productId !== null, fn (Builder $q) => $q->where('product_id', $productId))->latest('id')->limit(200)->get();
        $links = SharedLink::query()->where('target_type', RoadmapLink::TYPE)->whereIn('target_id', $shares->pluck('id'))->get()->keyBy('target_id');
        $names = Product::query()->whereIn('id', $shares->pluck('product_id')->filter())->pluck('name', 'id');
        $people = $this->access->names($shares->pluck('actor_id'));
        $rows = [];
        foreach ($shares as $share) {
            $link = $links->get($share->id);
            // The core removes a link long after it ended.
            if ($link !== null) {
                $name = $names->get((string) $share->product_id);
                $rows[] = [
                    'id' => $share->id, 'product' => is_string($name) ? $name : null, 'for' => $link->recipient, 'by' => $people[$share->actor_id] ?? '', 'dates' => $share->dates, 'products' => $share->products, 'goals' => $share->goals, 'states' => $share->states,
                    'until' => $link->expires_at->toIso8601String(), 'ended' => ! $link->isActive(), 'visited' => $link->last_accessed_at?->toIso8601String(),
                ];
            }
        }

        return $rows;
    }

    /** @return Builder<Initiative> */
    private function marked(?string $productId): Builder
    {
        // A closed product is not shown any more, on its own link either.
        return $this->open($productId)->where('outside', true)->whereIn('product_id', Product::query()->where('state', 'active')->select('id'));
    }

    /** @return Builder<Initiative> what is still to come, of one product or of all active ones */
    private function open(?string $productId): Builder
    {
        return Initiative::query()->whereIn('state', ['planned', 'in_progress'])
            ->when($productId !== null, fn (Builder $q) => $q->where('product_id', $productId), fn (Builder $q) => $q->whereIn('product_id', Product::query()->where('state', 'active')->select('id')));
    }

    /** @param \Closure(string, array<string, scalar>=): string $t */
    private static function when(Initiative $initiative, string $dates, RegionalFormat $format, \Closure $t): ?string
    {
        [$from, $to] = [$initiative->starts_on, $initiative->ends_on];
        $day = $to ?? $from;

        return match (true) {
            $day === null || $dates === 'none' => null,
            // The day itself is not in the page either.
            $dates === 'quarter' => $t("share.quarter.{$day->quarter}", ['year' => (string) $day->year]),
            default => implode(' - ', array_unique(array_map(fn ($d): string => $format->day($d->toDateString()), array_filter([$from, $to])))),
        };
    }
}
