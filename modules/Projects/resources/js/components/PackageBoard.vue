<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, ref, useId } from 'vue';
import WorkPackageController from '@/actions/Modules/Projects/Http/WorkPackageController';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';
import { useTouchDrag } from '@/lib/touch';
import { PACKAGE_COLUMNS, columnOf, leaves, statusFor } from '../packageBoard';
import type { PackageColumn } from '../packageBoard';
import { namesOf } from '../people';
import type { PackageData, ProjectDetails } from '../types';

const props = defineProps<{ project: ProjectDetails; canMove: boolean }>();
const emit = defineEmits<{ open: [PackageData] }>();

const uid = useId();
const dragged = ref<PackageData | null>(null);
const over = ref<string | null>(null);
const today = new Date().toLocaleDateString('sv');

const columns = computed(() => {
    const cards = leaves(props.project.work_packages);

    return PACKAGE_COLUMNS.map((key) => ({
        key,
        name:
            key === 'closed'
                ? t('projects:status.closed')
                : t(`projects:board.${key}`),
        cards: cards.filter((p) => columnOf(p) === key),
    }));
});

const parentOf = (p: PackageData) =>
    props.project.work_packages.find((x) => x.id === p.parent_id);

function move(p: PackageData, to: PackageColumn): void {
    const status = statusFor(p, to);

    if (status) {
        router.put(
            WorkPackageController.update.url([props.project.id, p.id]),
            // Only the status: the rest may have changed since the page came.
            { status },
            { preserveScroll: true, preserveState: true },
        );
    }
}

/** A column lights up only where the card may go. */
function mark(column: string | null): void {
    over.value =
        dragged.value && statusFor(dragged.value, column as PackageColumn)
            ? column
            : null;
}

function drop(column: string | null): void {
    const card = dragged.value;
    dragged.value = null;
    over.value = null;

    if (card && column) {
        move(card, column as PackageColumn);
    }
}

function chosen(p: PackageData, event: Event): void {
    const select = event.target as HTMLSelectElement;
    const to = select.value as PackageColumn;
    select.value = '';
    move(p, to);
}

const touch = useTouchDrag({
    start: (id) =>
        (dragged.value =
            props.project.work_packages.find((p) => p.id === id) ?? null),
    over: mark,
    drop: (cell) => drop(cell),
});
</script>

<template>
    <div class="flex gap-3 overflow-x-auto pb-2" data-test="package-board">
        <section
            v-for="column in columns"
            :key="column.key"
            class="w-64 shrink-0 rounded-lg border bg-muted/40 p-2"
            :class="over === column.key ? 'ring-2 ring-ring' : ''"
            :aria-label="column.name"
            :data-cell="column.key"
            @dragover.prevent="mark(column.key)"
            @dragleave="over = null"
            @drop.prevent="drop(column.key)"
        >
            <h3
                class="flex justify-between gap-2 px-1 pb-2 text-sm font-medium"
            >
                <span>{{ column.name }}</span>
                <span class="text-muted-foreground tabular-nums">{{
                    column.cards.length
                }}</span>
            </h3>
            <ul class="space-y-2">
                <li
                    v-for="p in column.cards"
                    :key="p.id"
                    class="space-y-2 rounded-md border bg-card p-3 text-sm"
                    :class="[
                        canMove
                            ? 'pointer-coarse:select-none pointer-coarse:[-webkit-touch-callout:none]'
                            : '',
                        dragged?.id === p.id
                            ? 'opacity-60 ring-2 ring-ring'
                            : '',
                    ]"
                    :draggable="canMove"
                    :data-card="p.id"
                    data-test="package-card"
                    @dragstart="
                        touch.holding()
                            ? $event.preventDefault()
                            : (dragged = p)
                    "
                    @dragend="dragged = null"
                    @touchstart.passive="canMove && touch.begin($event, p.id)"
                    @touchmove="touch.move($event)"
                    @touchend="touch.end($event)"
                    @touchcancel="
                        touch.cancel();
                        dragged = null;
                    "
                    @contextmenu="touch.holding() && $event.preventDefault()"
                >
                    <button
                        v-if="canMove"
                        type="button"
                        class="text-start font-medium break-words underline-offset-4 hover:underline"
                        @click="emit('open', p)"
                    >
                        <bdi>{{ p.name }}</bdi>
                    </button>
                    <p v-else class="font-medium break-words">
                        <bdi>{{ p.name }}</bdi>
                    </p>
                    <p
                        class="flex flex-wrap gap-x-2 gap-y-1 text-muted-foreground"
                    >
                        <bdi class="font-mono text-xs">{{ p.wbs_code }}</bdi>
                        <bdi v-if="parentOf(p)">{{ parentOf(p)!.name }}</bdi>
                        <span class="tabular-nums">{{
                            p.planned_minutes
                                ? $t('projects:hours_of', {
                                      booked: formatHours(p.booked_minutes),
                                      budget: formatHours(p.planned_minutes),
                                  })
                                : $t('projects:hours', {
                                      booked: formatHours(p.booked_minutes),
                                  })
                        }}</span>
                        <span v-if="p.percent_complete" class="tabular-nums">{{
                            $t('projects:board.percent', {
                                n: p.percent_complete,
                            })
                        }}</span>
                        <span
                            v-if="p.end_date"
                            :class="
                                p.status === 'open' && p.end_date < today
                                    ? 'font-medium text-destructive'
                                    : ''
                            "
                            ><bdi>{{ formatDay(p.end_date) }}</bdi>
                            <template
                                v-if="p.status === 'open' && p.end_date < today"
                                >{{ $t('projects:board.late') }}</template
                            ></span
                        >
                    </p>
                    <p
                        v-if="
                            p.owner_id &&
                            namesOf([p.owner_id], project.members).length
                        "
                    >
                        <bdi>{{
                            namesOf([p.owner_id], project.members)[0]
                        }}</bdi>
                    </p>
                    <template v-if="canMove">
                        <label class="sr-only" :for="`${uid}-${p.id}`">{{
                            $t('projects:board.move', { name: p.name })
                        }}</label>
                        <select
                            :id="`${uid}-${p.id}`"
                            class="h-7 w-full rounded-input border border-input bg-transparent px-2 text-xs"
                            data-test="move"
                            @change="chosen(p, $event)"
                        >
                            <option value="">
                                {{ $t('projects:board.move_to') }}
                            </option>
                            <template v-for="x in columns" :key="x.key">
                                <option
                                    v-if="statusFor(p, x.key)"
                                    :value="x.key"
                                >
                                    {{ x.name }}
                                </option>
                            </template>
                        </select>
                    </template>
                </li>
            </ul>
        </section>
    </div>
</template>
