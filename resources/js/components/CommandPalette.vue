<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { Search } from '@lucide/vue';
import type { LucideIcon } from '@lucide/vue';
import { useEventListener } from '@vueuse/core';
import { computed, nextTick, onUnmounted, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { commandPaletteOpen as open } from '@/composables/useCommandPalette';
import { useMainNav, useQuickActions } from '@/composables/useMainNav';
import { t } from '@/i18n/strings';
import { highlight } from '@/lib/highlight';
import { requestJson } from '@/lib/requestJson';
import { toUrl } from '@/lib/utils';
import type { NavItem } from '@/types';

/**
 * The command palette (PRD-CORE-08, S-0914): Ctrl or Cmd + K opens one field
 * for the pages of the menu, a few actions and, from two characters on, the
 * customers, projects, tasks and documents the server finds for the person.
 */
/** What choosing a result does in place of opening it, such as booking the time that was typed (S-1847). */
type Action = {
    url: string;
    data: Record<string, unknown>;
    done: string;
    undone: string;
};
type Entry = {
    id: string;
    title: string;
    code?: string | null;
    href: string;
    icon?: LucideIcon;
    action?: Action;
};
type Group = { key: string; label: string; entries: Entry[] };
type Found = {
    key: string;
    label: string;
    hits: {
        id: string;
        title: string;
        code: string | null;
        url: string;
        action?: Action;
    }[];
};

const MIN = 2;
const DEBOUNCE = 200;
const listId = 'command-palette-list';

// The button of the header; the menu has its own search field where it stands beside the page.
withDefaults(defineProps<{ trigger?: boolean }>(), { trigger: true });
onUnmounted(() => (open.value = false));

const query = ref('');
const found = ref<Found[]>([]);
const state = ref<'idle' | 'loading' | 'failed'>('idle');
const active = ref(0);
const field = ref<InstanceType<typeof Input> | null>(null);
let timer: ReturnType<typeof setTimeout> | undefined;
let request: AbortController | null = null;

// The same entries the menu shows: whatever it hides is not offered here either.
const nav = useMainNav();
const asEntry = (kind: string, item: NavItem): Entry => ({
    id: `${kind}:${toUrl(item.href)}`,
    title: item.title,
    href: toUrl(item.href) ?? '',
    icon: item.icon,
});
const pages = computed(() => nav.value.map((item) => asEntry('page', item)));
const actions = computed(() =>
    useQuickActions().map((item) => asEntry('action', item)),
);

const word = computed(() => query.value.trim());
const mayFind = computed(() => word.value.length >= MIN);

const groups = computed<Group[]>(() => {
    const text = word.value.toLocaleLowerCase();
    const fits = (entry: Entry) =>
        text === '' || entry.title.toLocaleLowerCase().includes(text);
    const all: Group[] = [
        {
            key: 'pages',
            label: t('core:search.group.pages'),
            entries: pages.value.filter(fits),
        },
        {
            key: 'actions',
            label: t('core:search.group.actions'),
            entries: actions.value.filter(fits),
        },
        ...found.value.map((group) => ({
            key: group.key,
            label: group.label,
            entries: group.hits.map((hit) => ({
                id: `${group.key}:${hit.id}`,
                title: hit.title,
                code: hit.code,
                href: hit.url,
                action: hit.action,
            })),
        })),
    ];

    return all.filter((group) => group.entries.length > 0);
});
const entries = computed(() => groups.value.flatMap((group) => group.entries));
const optionId = (entry: Entry) => `${listId}-${entry.id}`;
const current = computed(() => entries.value[active.value] ?? null);

function stop() {
    clearTimeout(timer);
    request?.abort();
    request = null;
}

async function load(text: string) {
    const mine = new AbortController();
    request = mine;

    try {
        const response = await fetch(`/search?q=${encodeURIComponent(text)}`, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
            signal: mine.signal,
        });

        if (!response.ok) {
            throw new Error(String(response.status));
        }

        const body = (await response.json()) as { groups: Found[] };
        if (request === mine) {
            found.value = body.groups;
            state.value = 'idle';
        }
    } catch {
        // An answer that was given up on is no failure.
        if (request === mine) {
            found.value = [];
            state.value = 'failed';
        }
    }
}

watch(query, () => {
    stop();
    active.value = 0;
    asked.value = null;
    refusal.value = '';

    if (!mayFind.value) {
        found.value = [];
        state.value = 'idle';

        return;
    }

    state.value = 'loading';
    timer = setTimeout(() => void load(word.value), DEBOUNCE);
});

// New results start at the first entry.
watch(entries, () => (active.value = 0));

watch(open, (is) => {
    stop();
    asked.value = null;
    refusal.value = '';
    query.value = '';
    found.value = [];
    state.value = 'idle';
    active.value = 0;

    if (is) {
        void nextTick(() => field.value?.$el?.focus());
    }
});

watch(active, () =>
    nextTick(() =>
        document
            .getElementById(current.value ? optionId(current.value) : '')
            ?.scrollIntoView?.({ block: 'nearest' }),
    ),
);

useEventListener('keydown', (event: KeyboardEvent) => {
    if (
        (event.metaKey || event.ctrlKey) &&
        !event.altKey &&
        !event.shiftKey &&
        event.key.toLowerCase() === 'k'
    ) {
        event.preventDefault();
        open.value = !open.value;
    }
});

function go(entry: Entry) {
    if (entry.action) {
        void act(entry.action);

        return;
    }

    open.value = false;
    router.visit(entry.href);
}

/** The action that lacks a text, and the text. */
const asked = ref<Action | null>(null);
const text = ref('');
const textField = ref<InstanceType<typeof Input> | null>(null);
const refusal = ref('');
const busy = ref(false);

type Undo = { undo?: Record<string, unknown> };

async function send(url: string, data: Record<string, unknown>) {
    busy.value = true;
    const answer = await requestJson<Undo>('PUT', url, data);
    busy.value = false;

    // The person stays where they are; a page that shows time shows it as it is now.
    if (answer.ok && usePage().component.startsWith('Timesheets::')) {
        router.reload();
    }

    return answer;
}

async function act(action: Action) {
    if (busy.value) {
        return;
    }

    refusal.value = '';
    const answer = await send(action.url, action.data);

    if (!answer.ok) {
        // Only what is missing is asked for.
        if (answer.field === 'description' && !action.data.description) {
            asked.value = action;
            text.value = '';
            void nextTick(() => textField.value?.$el?.focus());
        }

        refusal.value = answer.message ?? t('core:common.error_title');

        return;
    }

    open.value = false;
    const undo = answer.data.undo;
    toast.success(action.done, {
        duration: 10_000,
        action: undo && {
            label: t('core:search.undo'),
            onClick: () => void takeBack(action, undo),
        },
    });
}

async function takeBack(action: Action, undo: Record<string, unknown>) {
    const answer = await send(action.url, undo);

    if (answer.ok) {
        toast.success(action.undone);
    } else {
        toast.error(answer.message ?? t('core:common.error_title'));
    }
}

function withText() {
    if (asked.value && text.value.trim() !== '') {
        void act({
            ...asked.value,
            data: { ...asked.value.data, description: text.value.trim() },
        });
    }
}

const mayBook = computed(() =>
    (usePage().props.auth?.permissions ?? []).includes('timesheets.book'),
);

function keys(event: KeyboardEvent) {
    const count = entries.value.length;

    if (event.isComposing || count === 0) {
        return;
    }

    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        const step = event.key === 'ArrowDown' ? 1 : -1;
        active.value = (active.value + step + count) % count;
    } else if (event.key === 'Home' && event.ctrlKey) {
        event.preventDefault();
        active.value = 0;
    } else if (event.key === 'End' && event.ctrlKey) {
        event.preventDefault();
        active.value = count - 1;
    } else if (event.key === 'Enter' && current.value) {
        event.preventDefault();
        go(current.value);
    }
}
</script>

<template>
    <Button
        v-if="trigger"
        variant="ghost"
        size="icon"
        class="size-9 cursor-pointer pointer-coarse:size-10"
        :aria-label="$t('core:search.open')"
        aria-keyshortcuts="Control+K Meta+K"
        data-test="command-palette-trigger"
        @click="open = true"
    >
        <Search class="size-5 opacity-80" aria-hidden="true" />
    </Button>

    <Dialog v-model:open="open">
        <DialogContent
            class="top-[15%] translate-y-0 gap-0 overflow-hidden p-0 sm:max-w-xl"
            data-test="command-palette"
            @open-auto-focus.prevent="field?.$el?.focus()"
        >
            <DialogTitle class="sr-only">{{
                $t('core:search.title')
            }}</DialogTitle>
            <DialogDescription class="sr-only">{{
                $t('core:search.description')
            }}</DialogDescription>

            <div class="flex items-center gap-2 border-b ps-3 pe-12">
                <Search
                    class="size-4 shrink-0 text-muted-foreground"
                    aria-hidden="true"
                />
                <Input
                    ref="field"
                    v-model="query"
                    type="text"
                    role="combobox"
                    dir="auto"
                    autocomplete="off"
                    spellcheck="false"
                    maxlength="100"
                    aria-autocomplete="list"
                    aria-expanded="true"
                    :aria-controls="listId"
                    :aria-activedescendant="
                        current ? optionId(current) : undefined
                    "
                    :aria-label="$t('core:search.title')"
                    :placeholder="$t('core:search.placeholder')"
                    class="h-11 border-0 bg-transparent px-0 shadow-none focus-visible:ring-0 pointer-coarse:h-12"
                    data-test="command-palette-field"
                    @keydown="keys"
                />
            </div>

            <form
                v-if="asked"
                class="flex flex-wrap items-end gap-2 p-3"
                data-test="command-palette-ask"
                @submit.prevent="withText"
            >
                <label class="min-w-0 flex-1 space-y-1 text-sm">
                    <span>{{ $t('core:search.text_missing') }}</span>
                    <Input
                        ref="textField"
                        v-model="text"
                        dir="auto"
                        maxlength="500"
                        required
                        aria-describedby="command-palette-status"
                    />
                </label>
                <Button type="submit" :disabled="busy">{{
                    $t('core:search.confirm')
                }}</Button>
            </form>

            <div
                v-show="!asked"
                :id="listId"
                role="listbox"
                :aria-label="$t('core:search.title')"
                class="max-h-[60vh] overflow-y-auto p-1"
            >
                <div
                    v-for="group in groups"
                    :key="group.key"
                    role="group"
                    :aria-labelledby="`${listId}-${group.key}`"
                >
                    <div
                        :id="`${listId}-${group.key}`"
                        class="px-2 pt-2 pb-1 text-xs font-medium text-muted-foreground"
                        role="presentation"
                    >
                        {{ group.label }}
                    </div>
                    <div
                        v-for="entry in group.entries"
                        :id="optionId(entry)"
                        :key="entry.id"
                        role="option"
                        :aria-selected="entry.id === current?.id"
                        class="flex min-h-9 cursor-pointer items-center gap-2 rounded-md px-2 py-1.5 text-sm pointer-coarse:min-h-10"
                        :class="
                            entry.id === current?.id
                                ? 'bg-accent text-accent-foreground'
                                : ''
                        "
                        data-test="command-palette-option"
                        @mousedown.prevent
                        @mousemove="active = entries.indexOf(entry)"
                        @click="go(entry)"
                    >
                        <component
                            :is="entry.icon"
                            v-if="entry.icon"
                            class="size-4 shrink-0 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <span class="min-w-0 flex-1 truncate" dir="auto"
                            ><template
                                v-for="(part, index) in highlight(
                                    entry.title,
                                    word,
                                )"
                                :key="index"
                                ><mark
                                    v-if="part.match"
                                    class="bg-transparent font-semibold text-foreground underline underline-offset-2"
                                    >{{ part.text }}</mark
                                ><template v-else>{{
                                    part.text
                                }}</template></template
                            ></span
                        >
                        <bdi
                            v-if="entry.code"
                            class="shrink-0 text-xs text-muted-foreground tabular-nums"
                            >{{ entry.code }}</bdi
                        >
                    </div>
                </div>
            </div>

            <p
                id="command-palette-status"
                role="status"
                aria-live="polite"
                class="px-3 py-2 text-sm text-muted-foreground empty:hidden"
                data-test="command-palette-status"
            >
                <template v-if="refusal">{{ refusal }}</template>
                <template v-else-if="state === 'loading'">{{
                    $t('core:search.searching')
                }}</template>
                <template v-else-if="state === 'failed'">{{
                    $t('core:search.error')
                }}</template>
                <template v-else-if="mayFind && entries.length === 0">{{
                    $t('core:search.empty')
                }}</template>
                <template v-else-if="word !== '' && !mayFind">{{
                    $t('core:search.hint')
                }}</template>
                <template v-else-if="word === '' && mayBook">{{
                    $t('core:search.time_hint')
                }}</template>
            </p>
        </DialogContent>
    </Dialog>
</template>
