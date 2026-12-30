<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Models\User;
use App\Support\Lists;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Modules\Work\Contracts\ProductTasks;

/**
 * Who changed what in a release, an initiative or an idea. Names are looked up when somebody reads.
 *
 * @phpstan-type Line array{id: string, at: string, by: string, field: string, old: string|null, new: string|null}
 */
final class History
{
    public function __construct(private readonly Access $access, private readonly ProductTasks $tasks) {}

    public function note(string $kind, Release|Initiative|Goal|Idea $about, string $field, ?string $old, ?string $new, ?User $actor): void
    {
        ProductEvent::query()->create(['product_id' => $about->product_id, 'kind' => $kind, 'about_id' => $about->id, 'actor_id' => $actor?->id, 'field' => $field, 'old_value' => $old, 'new_value' => $new, 'occurred_at' => now()]);
    }

    /**
     * Saves and notes each field that changed; a new one is noted once.
     *
     * @param  list<string>  $fields
     */
    public function save(string $kind, Release|Initiative|Goal|Idea $about, array $fields, User $actor): void
    {
        $new = ! $about->exists;
        $changes = $new ? [] : array_filter(array_combine($fields, array_map(fn (string $f): array => [self::text($about->getOriginal($f)), self::text($about->getAttribute($f))], $fields)), fn (array $c): bool => $c[0] !== $c[1]);
        $about->save();
        if ($new) {
            $this->note($kind, $about, 'created', null, null, $actor);
        }
        foreach ($changes as $field => [$old, $now]) {
            $this->note($kind, $about, $field, $old, $now, $actor);
        }
    }

    /** @return list<Line> newest first, at most 200; what is about a task the person may not open is left out */
    public function of(string $id, User $user): array
    {
        $events = ProductEvent::query()->where('about_id', $id)->orderByDesc('occurred_at')->orderByDesc('id')->limit(200)->get();
        $people = $this->access->names([...$events->pluck('actor_id'), ...self::ids($events, 'responsible_id')]);
        /** @var array<string, string> $goals */
        $goals = Goal::query()->whereIn('id', [...self::ids($events, 'goal_id'), ...self::ids($events, 'parent_id')])->pluck('title', 'id')->all();
        $keys = array_column($this->tasks->rows(self::ids($events, 'item'), $user), 'key', 'id');
        $events = $events->reject(fn (ProductEvent $e): bool => $e->field === 'item' && ! isset($keys[$e->new_value ?? $e->old_value ?? '']));
        $word = fn (string $field, ?string $value): ?string => match (true) {
            $value === null => null,
            $field === 'responsible_id' => $people[$value] ?? '',
            in_array($field, ['goal_id', 'parent_id'], true) => $goals[$value] ?? '',
            $field === 'item' => $keys[$value] ?? '',
            default => $value,
        };

        return array_values($events->map(fn (ProductEvent $e): array => ['id' => $e->id, 'at' => $e->occurred_at->toIso8601String(), 'by' => $people[(string) $e->actor_id] ?? '', 'field' => $e->field, 'old' => $word($e->field, $e->old_value), 'new' => $word($e->field, $e->new_value)])->all());
    }

    /**
     * @param  Collection<int, ProductEvent>  $events
     * @return list<string> what stood in a field that holds ids
     */
    private static function ids(Collection $events, string $field): array
    {
        $found = $events->where('field', $field);

        return array_values(array_unique(Lists::strings([...$found->pluck('old_value'), ...$found->pluck('new_value')])));
    }

    private static function text(mixed $value): ?string
    {
        return match (true) {
            $value instanceof CarbonInterface => $value->toDateString(),
            is_bool($value) => $value ? '1' : '0',
            is_scalar($value) && (string) $value !== '' => (string) $value,
            default => null,
        };
    }
}
