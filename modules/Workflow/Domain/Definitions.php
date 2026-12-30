<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Workflow\Domain;

use App\Audit\AuditLog;
use App\I18n\Strings;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Workflow\Contracts\Workflow;
use Modules\Workflow\Contracts\WorkflowItems;
use Modules\Workflow\Contracts\Workflows;

/**
 * Workflows of the tenant (PRD-WF-01, PRD-WF-02). Items always run on the
 * version published last: publishing moves the items of every status that is
 * gone in the same transaction, so there is never an item without a status.
 *
 * @phpstan-import-type Status from Workflow
 *
 * Versions from before 0.20 have no roles, other and tell; they mean none.
 *
 * @phpstan-type Kept array{key: string, name: string, from: list<string>, to: string, who: string, require: list<string>, assign: string, roles?: list<string>, other?: bool, tell?: list<string>}
 * @phpstan-type Content array{statuses: list<Status>, transitions: list<Kept>}
 */
final class Definitions implements Workflows
{
    private const int MAX_STATUSES = 30;

    private const int MAX_TRANSITIONS = 100;

    /** @var array<string, Workflow|null> read once per request, tenant and language */
    private array $read = [];

    public function __construct(
        private readonly WorkflowItems $items,
        private readonly Strings $strings,
        private readonly TenantContext $tenant,
        private readonly AuditLog $audit,
    ) {}

    public function choices(): array
    {
        $this->standard('simple');
        $list = WorkflowDefinition::query()->whereNotNull('current_version_id')->orderBy('id')->get()->map(fn (WorkflowDefinition $d): array => ['id' => $d->id, 'name' => $this->word($d->name)])->all();
        usort($list, fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        return $list;
    }

    public function find(string $id): ?Workflow
    {
        $key = implode('|', [$this->tenant->id(), app()->getLocale(), $id]);
        if (! array_key_exists($key, $this->read)) {
            $definition = WorkflowDefinition::query()->find($id);
            $version = $definition === null ? null : WorkflowVersion::query()->find($definition->current_version_id);
            $this->read[$key] = $definition === null || $version === null ? null : $this->readable($definition, $version);
        }

        return $this->read[$key];
    }

    /** The workflow as it was published with a number. */
    public function version(string $id, int $no): ?Workflow
    {
        // The column holds 32 bits; a larger number is an error to some databases.
        $definition = $no > 2 ** 31 - 1 ? null : WorkflowDefinition::query()->find($id);
        $version = $definition === null ? null : WorkflowVersion::query()->where('workflow_definition_id', $id)->where('version_no', $no)->first();

        return $definition === null || $version === null ? null : $this->readable($definition, $version);
    }

    public function standard(string $template): Workflow
    {
        $definition = WorkflowDefinition::query()->where('standard', $template)->first();
        if ($definition === null) {
            try {
                $definition = DB::transaction(fn (): WorkflowDefinition => $this->make("workflow:template.{$template}", $template, $template, null));
            } catch (UniqueConstraintViolationException) {
                // Somebody else was first.
                $definition = WorkflowDefinition::query()->where('standard', $template)->firstOrFail();
            }
        }

        return $this->find($definition->id) ?? throw new \LogicException('A workflow has a published version.');
    }

    public function create(string $name, string $template, User $actor): WorkflowDefinition
    {
        return DB::transaction(function () use ($name, $template, $actor): WorkflowDefinition {
            $definition = $this->make($name, $template, null, $actor);
            $this->audit->record('workflow.created', $definition, ['name' => $name, 'template' => $template], $actor);

            return $definition;
        });
    }

    /**
     * Publish a new version. Every status with items that is gone needs one
     * that takes its place.
     *
     * @param  Content  $content
     * @param  array<string, string>  $replace  status that is gone => status that takes its items
     * @param  int  $seen  version the author started from
     */
    public function publish(string $id, string $name, array $content, array $replace, int $seen, User $actor): void
    {
        self::check($content);
        DB::transaction(function () use ($id, $name, $content, $replace, $seen, $actor): void {
            $definition = WorkflowDefinition::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $current = WorkflowVersion::query()->findOrFail($definition->current_version_id);
            if ($current->version_no !== $seen) {
                self::refuse('workflow', 'changed_meanwhile');
            }
            $categories = array_column($content['statuses'], 'category', 'key');
            $map = [];
            foreach ($current->content['statuses'] as $status) {
                $to = isset($categories[$status['key']]) ? $status['key'] : ($replace[$status['key']] ?? null);
                if ($to !== null && isset($categories[$to])) {
                    $map[$status['key']] = ['status' => $to, 'category' => $categories[$to]];
                }
            }
            $homeless = array_diff_key(array_filter($this->items->countByStatus($definition->id)), $map);
            if ($homeless !== []) {
                self::refuse('replace', 'needs_replacement');
            }
            $version = WorkflowVersion::query()->create(['workflow_definition_id' => $definition->id, 'version_no' => $current->version_no + 1, 'content' => $content, 'published_by' => $actor->id]);
            $definition->update(['name' => $name, 'current_version_id' => $version->id]);
            $this->items->follow($definition->id, $map, $actor->id);
            // The names of the statuses that nobody else has to look at any more (WFL-6).
            [$old, $new] = [$this->readable($definition, $current), $this->readable($definition, $version)];
            $lost = array_values(array_map(fn (array $s): string => $s['name'], array_filter($new->statuses, fn (array $s): bool => $old->status($s['key']) !== null && $old->checked($s['key']) && ! $new->checked($s['key']))));
            $this->audit->record('workflow.published', $definition, ['name' => $name, 'version' => $version->version_no, ...($lost === [] ? [] : ['check_removed' => $lost]), 'replaced' => array_filter($replace, fn (string $to, string $from): bool => ! isset($categories[$from]), ARRAY_FILTER_USE_BOTH)], $actor);
        }, 3);
        $this->read = [];
    }

    public function delete(string $id, User $actor): void
    {
        DB::transaction(function () use ($id, $actor): void {
            $definition = WorkflowDefinition::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($definition->standard !== null || $this->items->uses($definition->id)) {
                self::refuse('workflow', 'in_use');
            }
            $this->audit->record('workflow.deleted', $definition, ['name' => $definition->name], $actor);
            $definition->delete();
        });
        $this->read = [];
    }

    /** The words of a string key, or the text itself. */
    public function word(string $text): string
    {
        return preg_match('/^workflow:[a-z_.]+\z/', $text) === 1 ? $this->strings->get($text) : $text;
    }

    /**
     * A workflow people can work with: every status can be reached from the
     * first one, and one of them ends the work.
     *
     * @param  Content  $content
     */
    private static function check(array $content): void
    {
        $statuses = array_column($content['statuses'], 'category', 'key');
        $keys = array_column($content['transitions'], 'key');
        if ($statuses === [] || count($content['statuses']) !== count($statuses) || count($statuses) > self::MAX_STATUSES || count($keys) !== count(array_unique($keys)) || count($keys) > self::MAX_TRANSITIONS) {
            self::refuse('workflow', 'invalid');
        }
        if (! in_array('done', $statuses, true) || $content['statuses'][0]['category'] === 'done') {
            self::refuse('workflow', 'no_end');
        }
        $names = array_map(mb_strtolower(...), array_column($content['statuses'], 'name'));
        if (count($names) !== count(array_unique($names))) {
            self::refuse('workflow', 'same_name');
        }
        foreach ($content['transitions'] as $t) {
            if (! isset($statuses[$t['to']]) || array_diff($t['from'], array_keys($statuses)) !== []) {
                self::refuse('workflow', 'invalid');
            }
        }
        $reached = [$content['statuses'][0]['key'] => true];
        do {
            $before = count($reached);
            foreach ($content['transitions'] as $t) {
                if ($t['from'] === [] || array_intersect($t['from'], array_keys($reached)) !== []) {
                    $reached[$t['to']] = true;
                }
            }
        } while (count($reached) > $before);
        if (count($reached) < count($statuses)) {
            self::refuse('workflow', 'unreachable');
        }
    }

    private function make(string $name, string $template, ?string $standard, ?User $actor): WorkflowDefinition
    {
        $definition = WorkflowDefinition::query()->create(['name' => $name, 'template' => $template, 'standard' => $standard]);
        $version = WorkflowVersion::query()->create(['workflow_definition_id' => $definition->id, 'version_no' => 1, 'content' => Templates::content($template, isset($this->items->needs()[Workflow::APPROVAL])), 'published_by' => $actor?->id]);
        $definition->update(['current_version_id' => $version->id]);

        return $definition;
    }

    private function readable(WorkflowDefinition $definition, WorkflowVersion $version): Workflow
    {
        return new Workflow(
            $definition->id,
            $this->word($definition->name),
            array_map(fn (array $s): array => [...$s, 'name' => $this->word($s['name'])], $version->content['statuses']),
            array_map(fn (array $t): array => ['roles' => [], 'other' => false, 'tell' => [], ...$t, 'name' => $this->word($t['name'])], $version->content['transitions']),
        );
    }

    private static function refuse(string $field, string $why): never
    {
        throw ValidationException::withMessages([$field => __("workflow:errors.{$why}")]);
    }
}
