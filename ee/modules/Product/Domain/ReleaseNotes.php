<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Ai\Gateway;
use App\Audit\AuditLog;
use App\I18n\Locales;
use App\I18n\TenantLanguages;
use App\Models\User;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Work\Contracts\ProductTasks;

/**
 * Notes of a release, from its finished tasks to a published version (S-2065). The caller checks the permissions.
 *
 * @phpstan-type Offer array{tasks: list<string>, count: int, texts: array<string, string>}
 */
final class ReleaseNotes
{
    /** What the notes ask AI for; it is off until the company switches it on. */
    public const string AI = 'product.notes';

    private const array GROUPS = ['story' => 'new', 'bug' => 'repaired'];

    public function __construct(private readonly ProductTasks $tasks, private readonly Settings $settings, private readonly TenantLanguages $languages, private readonly TenantContext $context, private readonly AuditLog $audit, private readonly Gateway $ai) {}

    /** @return list<string> the languages of the company, its own first */
    public function languages(): array
    {
        $own = Locales::normalize($this->context->current()->default_locale);

        return array_values(array_unique([$own, ...$this->languages->forOrganization()]));
    }

    /** @return array{texts: array<string, string>, tasks: list<string>, saved_at: string}|null */
    public function draft(Release $release): ?array
    {
        $draft = $this->unpublished($release);

        return $draft === null ? null : ['texts' => $draft->texts, 'tasks' => $draft->tasks, 'saved_at' => $draft->updated_at->toIso8601String()];
    }

    /** @return list<array{version: int, texts: array<string, string>, published_at: string}> the last one first */
    public function versions(Release $release): array
    {
        return array_values(ReleaseNote::query()->where('release_id', $release->id)->whereNotNull('version')->orderByDesc('version')->get()
            ->map(fn (ReleaseNote $n): array => ['version' => (int) $n->version, 'texts' => $n->texts, 'published_at' => (string) $n->published_at?->toIso8601String()])->all());
    }

    /**
     * Titles of finished tasks that are in no notes yet, by groups, in each language of the company: only tasks the
     * writer may open, without key and names of people, and without those with the label for inside.
     *
     * @return Offer
     */
    public function offer(Release $release, User $user): array
    {
        $known = array_merge(...array_values(array_map(fn (ReleaseNote $n): array => $n->tasks, ReleaseNote::query()->where('release_id', $release->id)->get()->all())));
        $inside = $this->settings->get('product.internal_label');
        $inside = mb_strtolower(trim(is_string($inside) ? $inside : ''));
        $groups = ['new' => [], 'better' => [], 'repaired' => []];
        $ids = [];
        foreach ($this->tasks->finished($release->id, $user) as $task) {
            if (! in_array($task['id'], $known, true) && ! in_array($inside, array_map(mb_strtolower(...), $task['labels']), true)) {
                $groups[self::GROUPS[(string) $task['kind']] ?? 'better'][] = $task['title'];
                $ids[] = $task['id'];
            }
        }
        $texts = [];
        foreach ($this->languages() as $locale) {
            $parts = array_map(fn (string $group, array $titles): string => __("product:notes.group.{$group}", [], $locale)."\n".implode("\n", array_map(fn (string $t): string => "- {$t}", $titles)), array_keys(array_filter($groups)), array_filter($groups));
            $texts[$locale] = implode("\n\n", $parts);
        }

        return ['tasks' => $ids, 'count' => count($ids), 'texts' => $texts];
    }

    /**
     * @param  array<string, string>  $texts
     * @param  list<string>  $tasks  what was offered and is in it now
     * @param  string|null  $seen  when the draft was saved that the writer began with; null for none
     */
    public function save(Release $release, array $texts, array $tasks, ?string $seen, User $actor): void
    {
        DB::transaction(function () use ($release, $texts, $tasks, $seen, $actor): void {
            $this->locked($release);
            if (($this->draft($release)['saved_at'] ?? null) !== $seen) {
                throw ValidationException::withMessages(['texts' => __('product:errors.notes_meanwhile')]);
            }
            $draft = $this->unpublished($release) ?? new ReleaseNote(['release_id' => $release->id, 'tasks' => []]);
            $draft->fill(['texts' => $texts, 'tasks' => array_values(array_unique([...$draft->tasks, ...$tasks])), 'actor_id' => $actor->id])->save();
        }, 3);
    }

    /** @param bool $partly also when the text of a language is missing */
    public function publish(Product $product, Release $release, bool $partly, User $actor): int
    {
        return DB::transaction(function () use ($product, $release, $partly, $actor): int {
            $this->locked($release);
            $draft = $this->unpublished($release);
            if ($draft === null || $draft->texts === []) {
                throw ValidationException::withMessages(['texts' => __('product:errors.notes_empty')]);
            }
            $missing = array_values(array_diff($this->languages(), array_keys($draft->texts)));
            if ($missing !== [] && ! $partly) {
                throw ValidationException::withMessages(['partly' => __('product:errors.notes_missing', ['languages' => implode(', ', $missing)])]);
            }
            $last = ReleaseNote::query()->where('release_id', $release->id)->max('version');
            $version = (is_numeric($last) ? (int) $last : 0) + 1;
            $draft->fill(['version' => $version, 'published_at' => now(), 'actor_id' => $actor->id])->save();
            $this->audit->record('product.notes_published', $release, ['name' => $release->label(), 'product' => $product->key, 'version' => (string) $version], $actor);

            return $version;
        }, 3);
    }

    /** @return list<array{release: string, texts: array<string, string>}> the last published notes of the latest releases that are out, to answer an idea with */
    public function latest(Product $product): array
    {
        $found = [];
        foreach (Release::query()->where('product_id', $product->id)->where('state', 'released')->orderByDesc('released_on')->limit(10)->get(Release::LISTED) as $release) {
            $note = $this->versions($release)[0] ?? null;
            if ($note !== null) {
                $found[] = ['release' => $release->label(), 'texts' => $note['texts']];
            }
        }

        return $found;
    }

    public static function published(Release $release): bool
    {
        return ReleaseNote::query()->where('release_id', $release->id)->whereNotNull('version')->exists();
    }

    public function mayAsk(User $user): bool
    {
        return $this->ai->available($user, self::AI);
    }

    /** Sentences from the lines of a draft, as a proposal: nothing is kept of it before a person saves it. */
    public function propose(string $text, string $locale, User $user): string
    {
        return $this->ai->ask($user, self::AI, ['texts' => $text], (string) __('product:ai.notes_task', [], $locale), $locale)->text;
    }

    private function unpublished(Release $release): ?ReleaseNote
    {
        return ReleaseNote::query()->where('release_id', $release->id)->whereNull('version')->first();
    }

    /** One writer at a time. */
    private function locked(Release $release): void
    {
        $now = Release::query()->lockForUpdate()->findOrFail($release->id);
        if ($now->state === 'dropped') {
            throw ValidationException::withMessages(['texts' => __('product:errors.release_closed')]);
        }
    }
}
