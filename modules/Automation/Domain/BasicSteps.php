<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Automation\Domain;

use App\Audit\AuditLog;
use App\Automation\Automations;
use App\Automation\AutomationSource;
use App\Automation\Causation;
use App\Automation\Done;
use App\Automation\Happened;
use App\Integrations\Chat;
use App\Models\User;
use App\Support\Lists;
use Illuminate\Validation\ValidationException;

/**
 * Steps every rule can take, whatever set it off.
 */
final class BasicSteps extends AutomationSource
{
    private const int MAX_PEOPLE = 50;

    public function __construct(private readonly Automations $automations, private readonly Chat $chat, private readonly AuditLog $audit, private readonly Causation $causation) {}

    /** What goes to the chat tool leaves the company: what AI wrote needs a person first. */
    public function outward(): array
    {
        return ['automation.chat'];
    }

    public function actions(User $user, ?string $projectId): array
    {
        $roles = [['value' => 'owner', 'text' => (string) __('automation:who.owner')], ['value' => 'actor', 'text' => (string) __('automation:who.actor')]];
        foreach ($this->automations->sources() as $source) {
            array_push($roles, ...$source->roles());
        }
        $people = array_values(User::query()->whereNull('deactivated_at')->whereNotIn('user_type', ['portal', 'service'])->orderBy('name')->get(['id', 'name'])->map(fn (User $u): array => ['value' => $u->id, 'text' => $u->name])->all());

        return [
            ['key' => 'automation.notify', 'label' => 'automation:do.notify', 'items' => null, 'settings' => [
                ['key' => 'to', 'label' => 'automation:set.to', 'kind' => 'choices', 'required' => true, 'options' => [...$roles, ...$people]],
                ['key' => 'text', 'label' => 'automation:set.text', 'kind' => 'long', 'required' => true],
            ]],
            // Offered only while an administrator has added the address of the chat tool (BL-064), and only to who may
            // manage settings: the room belongs to the company, not to a project.
            ...($this->chat->enabled() && $user->can('core.settings.manage') ? [['key' => 'automation.chat', 'label' => 'automation:do.chat', 'items' => null, 'settings' => [
                ['key' => 'text', 'label' => 'automation:set.text', 'kind' => 'long', 'required' => true],
            ]]] : []),
        ];
    }

    public function act(string $action, array $settings, Happened $happened, User $as, bool $trial): Done
    {
        if ($action === 'automation.chat') {
            return $this->chat($settings, $trial, $as);
        }
        $ids = [];
        foreach (is_array($settings['to'] ?? null) ? $settings['to'] : [] as $to) {
            if (is_string($to)) {
                array_push($ids, ...$this->who($to, $happened, $as));
            }
        }
        $users = User::query()->whereIn('id', array_unique($ids))->whereNull('deactivated_at')->whereNotIn('user_type', ['portal', 'service'])->orderBy('name')->limit(self::MAX_PEOPLE)->get();
        if ($users->isEmpty()) {
            throw ValidationException::withMessages(['to' => __('automation:run.nobody')]);
        }
        if (! $trial) {
            $link = $happened->itemId === null ? null : $this->automations->source((string) $this->automations->itemsOf($happened->trigger))?->link($happened->itemId);
            foreach ($users as $user) {
                $user->notify(new RuleNotice('automation.message', 'automation:notice.message', ['text' => is_string($settings['text'] ?? null) ? $settings['text'] : ''], $link));
            }
        }

        return new Done((string) __('automation:did.notify', ['names' => implode(', ', Lists::strings($users->pluck('name')))]));
    }

    /** @param array<string, mixed> $settings */
    private function chat(array $settings, bool $trial, User $as): Done
    {
        if (! $this->chat->enabled() || ! $as->can('core.settings.manage')) {
            throw ValidationException::withMessages(['text' => __('automation:errors.chat_off')]);
        }
        // The message may be dropped (nothing to say, or too many in the last minutes): the log says so.
        $posted = $trial || $this->chat->post(is_string($settings['text'] ?? null) ? $settings['text'] : '');

        if ($posted && ! $trial) {
            $this->audit->record('automation.chat_sent', null, ['rule' => array_slice($this->causation->rules(), -1)[0] ?? null], $as);
        }

        return new Done((string) __($posted ? 'automation:did.chat' : 'automation:did.chat_dropped'));
    }

    /** @return list<string> */
    private function who(string $to, Happened $happened, User $as): array
    {
        if ($to === 'owner') {
            return [$as->id];
        }
        if ($to === 'actor') {
            return $happened->actorId === null ? [] : [$happened->actorId];
        }
        if (! str_contains($to, '.')) {
            return [$to];
        }

        return $happened->itemId === null ? [] : $this->automations->source(explode('.', $to)[0])?->people($happened->itemId, $to) ?? [];
    }
}
