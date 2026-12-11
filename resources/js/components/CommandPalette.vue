<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Search } from '@lucide/vue';
import {
    ListboxContent,
    ListboxFilter,
    ListboxGroup,
    ListboxGroupLabel,
    ListboxItem,
    ListboxRoot,
} from 'reka-ui';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import SearchController from '@/actions/App/Http/Controllers/SearchController';
import OfflineController from '@/actions/Modules/Timesheets/Http/OfflineController';
import TimerController from '@/actions/Modules/Timesheets/Http/TimerController';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { useNavigation } from '@/composables/useNavigation';
import { t } from '@/i18n/strings';
import { formatHours, parseHours } from '@/lib/hours';
import { readQuickEntry } from '@/lib/quickEntry';
import { requestJson } from '@/lib/requestJson';
import { toUrl } from '@/lib/utils';

/** Search and quick entry from everywhere, Ctrl+K (S-0914, PRD-TIME-03). */
type Hit = { id: string; title: string; hint: string; href: string | null };
type Group = { module: string; hits: Hit[] };

const open = ref(false);
const text = ref('');
const groups = ref<Group[]>([]);
const today = ref('');
const failed = ref(false);
const waiting = ref(false);
const pages = useNavigation();

const entry = computed(() => readQuickEntry(text.value));
// With a time in front only work packages make sense.
const shown = computed(() =>
    entry.value.minutes === null
        ? groups.value
        : groups.value.filter((g) => g.module === 'timesheets'),
);
const shownPages = computed(() => {
    if (entry.value.minutes !== null) {
        return [];
    }

    const words = entry.value.words.toLocaleLowerCase();

    return pages.value.filter((p) =>
        p.title.toLocaleLowerCase().includes(words),
    );
});

let asked = 0;
let timer: ReturnType<typeof setTimeout> | undefined;

watch(text, () => {
    clearTimeout(timer);
    failed.value = false;

    if (entry.value.minutes === null && entry.value.words.length < 2) {
        asked++;
        waiting.value = false;
        groups.value = [];

        return;
    }

    waiting.value = true;
    timer = setTimeout(find, 200);
});

async function find(): Promise<void> {
    const mine = ++asked;
    const result = await requestJson<{ groups: Group[]; today: string }>(
        'POST',
        SearchController.url(),
        { words: entry.value.words.slice(0, 100) },
    );

    // An answer that was overtaken is dropped.
    if (mine !== asked) {
        return;
    }

    waiting.value = false;
    failed.value = !result.ok;
    groups.value = result.ok ? result.data.groups : [];
    today.value = result.ok ? result.data.today : today.value;
}

// The entry of time for the chosen work package.
const chosen = ref<Hit | null>(null);
const form = ref({ hours: '', date: '', description: '' });
const errors = ref<Record<string, string | undefined>>({});
const busy = ref(false);
let key = '';

function choose(hit: Hit): void {
    if (hit.href !== null) {
        go(hit.href);

        return;
    }

    chosen.value = hit;
    errors.value = {};
    // One key per entry: sent twice, it is booked once.
    key = crypto.randomUUID();
    form.value = {
        hours:
            entry.value.minutes === null
                ? ''
                : formatHours(entry.value.minutes),
        date: today.value,
        description: '',
    };
}

function go(href: string): void {
    open.value = false;
    router.visit(href);
}

async function book(): Promise<void> {
    const minutes = parseHours(form.value.hours);

    if (chosen.value === null || busy.value) {
        return;
    }

    if (minutes === null || minutes === 0) {
        errors.value = { hours: t('timesheets:quick.invalid') };

        return;
    }

    busy.value = true;
    const result = await requestJson('POST', OfflineController.store.url(), {
        key,
        work_package_id: chosen.value.id,
        date: form.value.date,
        minutes,
        description: form.value.description || null,
    });
    busy.value = false;

    if (!result.ok) {
        errors.value = {
            hours: result.message ?? t('core:palette.failed'),
        };

        return;
    }

    toast.success(
        t('timesheets:quick.booked', {
            hours: formatHours(minutes),
            package: chosen.value.title,
        }),
    );
    open.value = false;
    router.reload();
}

function startTimer(): void {
    const id = chosen.value?.id;
    open.value = false;
    router.post(TimerController.start.url(), { work_package_id: id });
}

watch(open, (is) => {
    if (is) {
        text.value = '';
        groups.value = [];
        chosen.value = null;
    }
});

function onKey(event: KeyboardEvent): void {
    if (
        (event.ctrlKey || event.metaKey) &&
        !event.altKey &&
        !event.shiftKey &&
        event.key.toLowerCase() === 'k'
    ) {
        event.preventDefault();
        open.value = !open.value;
    }
}

onMounted(() => window.addEventListener('keydown', onKey));
onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKey);
    clearTimeout(timer);
});

const rowClass =
    'flex cursor-pointer items-baseline justify-between gap-3 rounded-md px-3 py-2 text-sm outline-none data-[highlighted]:bg-accent data-[highlighted]:text-accent-foreground';
</script>

<template>
    <Button
        variant="ghost"
        size="icon"
        :aria-label="$t('core:palette.open')"
        aria-keyshortcuts="Control+K Meta+K"
        data-test="palette-open"
        @click="open = true"
    >
        <Search class="size-5" />
    </Button>
    <Dialog v-model:open="open">
        <DialogContent class="sm:max-w-xl" data-test="palette">
            <DialogTitle class="pe-8">{{
                $t('core:palette.title')
            }}</DialogTitle>
            <DialogDescription>{{
                $t('core:palette.description')
            }}</DialogDescription>

            <form v-if="chosen" class="space-y-4" @submit.prevent="book">
                <p class="font-medium">
                    <bdi>{{ chosen.title }}</bdi>
                    <span class="block text-sm text-muted-foreground"
                        ><bdi>{{ chosen.hint }}</bdi></span
                    >
                </p>
                <div class="grid gap-4 sm:grid-cols-2">
                    <TextField
                        v-model="form.hours"
                        name="hours"
                        :label="$t('timesheets:quick.hours')"
                        :errors="errors"
                        autocomplete="off"
                    />
                    <TextField
                        v-model="form.date"
                        name="date"
                        type="date"
                        :label="$t('timesheets:quick.date')"
                        :errors="errors"
                    />
                </div>
                <TextField
                    v-model="form.description"
                    name="description"
                    :label="$t('timesheets:quick.description')"
                    :errors="errors"
                    :maxlength="2000"
                    autocomplete="off"
                />
                <div class="flex flex-wrap gap-2">
                    <Button type="submit" :disabled="busy">{{
                        $t('timesheets:quick.save')
                    }}</Button>
                    <Button
                        type="button"
                        variant="outline"
                        @click="startTimer"
                        >{{ $t('timesheets:quick.timer') }}</Button
                    >
                    <Button
                        type="button"
                        variant="ghost"
                        @click="chosen = null"
                        >{{ $t('core:palette.back') }}</Button
                    >
                </div>
            </form>

            <ListboxRoot v-else highlight-on-hover class="grid gap-3">
                <ListboxFilter
                    v-model="text"
                    auto-focus
                    dir="auto"
                    :aria-label="$t('core:palette.title')"
                    :placeholder="$t('core:palette.placeholder')"
                    class="h-10 w-full rounded-input border border-input bg-transparent px-3 text-sm outline-none focus-visible:ring-2 focus-visible:ring-ring"
                />
                <ListboxContent
                    class="max-h-[50vh] overflow-y-auto"
                    :aria-label="$t('core:palette.title')"
                >
                    <ListboxGroup
                        v-for="group in shown"
                        :key="group.module"
                        class="pb-2"
                    >
                        <ListboxGroupLabel
                            class="px-3 py-1 text-xs font-medium text-muted-foreground"
                            >{{
                                group.module === 'timesheets'
                                    ? $t('core:palette.book')
                                    : $t(`${group.module}:title`)
                            }}</ListboxGroupLabel
                        >
                        <ListboxItem
                            v-for="hit in group.hits"
                            :key="hit.id"
                            :value="`${group.module}:${hit.id}`"
                            :class="rowClass"
                            @select.prevent="choose(hit)"
                        >
                            <bdi class="truncate">{{ hit.title }}</bdi>
                            <bdi
                                class="max-w-1/2 shrink-0 truncate text-xs text-muted-foreground"
                                >{{ hit.hint }}</bdi
                            >
                        </ListboxItem>
                    </ListboxGroup>
                    <ListboxGroup v-if="shownPages.length > 0">
                        <ListboxGroupLabel
                            class="px-3 py-1 text-xs font-medium text-muted-foreground"
                            >{{ $t('core:palette.pages') }}</ListboxGroupLabel
                        >
                        <ListboxItem
                            v-for="item in shownPages"
                            :key="toUrl(item.href)"
                            :value="`page:${toUrl(item.href)}`"
                            :class="rowClass"
                            @select.prevent="go(toUrl(item.href) ?? '/')"
                            >{{ item.title }}</ListboxItem
                        >
                    </ListboxGroup>
                </ListboxContent>
                <p v-if="failed" role="alert" class="text-sm text-destructive">
                    {{ $t('core:palette.failed') }}
                </p>
                <p
                    v-else-if="
                        !waiting &&
                        shown.length === 0 &&
                        shownPages.length === 0
                    "
                    role="status"
                    class="text-sm text-muted-foreground"
                >
                    {{ $t('core:palette.nothing') }}
                </p>
            </ListboxRoot>
        </DialogContent>
    </Dialog>
</template>
