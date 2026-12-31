<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { CalendarClock } from '@lucide/vue';
import { computed, ref } from 'vue';
import InitiativeController from '@/actions/Modules/Product/Http/InitiativeController';
import MoveMenu from '@/components/MoveMenu.vue';
import { formatDay, formatPlain } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { useTouchDrag } from '@/lib/touch';
import type { Initiative, Named } from '../types';
import { COLORS, HORIZONS } from '../types';
import ProgressBar from './ProgressBar.vue';

/**
 * Initiatives in three columns, now, next and later, in lanes (S-1935). A card moves with the mouse, with a finger or
 * by its menu; the lane says what it belongs to and does not change that way.
 */
const props = defineProps<{
    initiatives: Initiative[];
    /** What the lanes are; empty for none. */
    lanes: string;
    /** Several products are shown: each card says whose it is. */
    several: boolean;
    editable: (initiative: Initiative) => boolean;
}>();
const emit = defineEmits<{
    place: [initiative: Initiative, horizon: string, before: string | null];
}>();

type Lane = Named & { cards: Initiative[] };

function lanesOf(i: Initiative): Named[] {
    switch (props.lanes) {
        case 'goal':
            return i.goal ? [i.goal] : [];
        case 'product':
            return [i.product];
        case 'team':
            return i.projects;
        case 'person':
            return i.responsible ? [i.responsible] : [];
        default:
            return [{ id: 'all', name: '' }];
    }
}

const rows = computed<Lane[]>(() => {
    const found = new Map<string, Lane>();
    const without: Lane = {
        id: 'none',
        name: t(`product:roadmap.without.${props.lanes || 'goal'}`),
        cards: [],
    };

    for (const i of props.initiatives) {
        const own = lanesOf(i);

        if (own.length === 0) {
            without.cards.push(i);
        }

        for (const lane of own) {
            const known = found.get(lane.id) ?? { ...lane, cards: [] };
            known.cards.push(i);
            found.set(lane.id, known);
        }
    }

    return [
        ...[...found.values()].sort((a, b) => a.name.localeCompare(b.name)),
        // Those without one stand at the end.
        ...(without.cards.length ? [without] : []),
    ];
});
const cell = (lane: Lane, horizon: string) =>
    lane.cards.filter((i) => i.horizon === horizon);
/** Each initiative once, also when it stands in two lanes. */
const total = (horizon: string) =>
    props.initiatives.filter((i) => i.horizon === horizon).length;

const dragged = ref<{ card: Initiative; lane: string } | null>(null);
const over = ref<string | null>(null);

function mark(target: string | null): void {
    over.value =
        target && target.split('|')[0] === dragged.value?.lane ? target : null;
}

function drop(target: string | null, before: string | null): void {
    const from = dragged.value;
    dragged.value = null;
    over.value = null;
    const [lane, horizon] = target?.split('|') ?? [];

    if (from && horizon && lane === from.lane && before !== from.card.id) {
        emit('place', from.card, horizon, before);
    }
}

function pick(key: string): void {
    const [lane, id] = key.split('|');
    const card = props.initiatives.find((i) => i.id === id);
    dragged.value = card ? { card, lane } : null;
}
const touch = useTouchDrag({
    start: pick,
    over: mark,
    drop: (target, card) => drop(target, card?.split('|')[1] ?? null),
});

function options(card: Initiative, cards: Initiative[]) {
    const at = cards.indexOf(card);

    return [
        ...HORIZONS.filter((h) => h !== card.horizon).map((h) => ({
            value: h,
            text: t(`product:horizon.${h}`),
        })),
        ...(at > 0
            ? [{ value: 'up', text: t('product:roadmap.earlier') }]
            : []),
        ...(at < cards.length - 1
            ? [{ value: 'down', text: t('product:roadmap.later') }]
            : []),
    ];
}

function choose(card: Initiative, cards: Initiative[], to: string): void {
    const at = cards.indexOf(card);

    if (to === 'up') {
        emit('place', card, card.horizon, cards[at - 1].id);
    } else if (to === 'down') {
        // Right after the next one of the lane, not at the end of the whole column.
        const column = props.initiatives.filter(
            (i) => i.horizon === card.horizon,
        );
        const next = column[column.indexOf(cards[at + 1]) + 1];
        emit('place', card, card.horizon, next?.id ?? null);
    } else {
        emit('place', card, to, null);
    }
}
</script>

<template>
    <div class="overflow-x-auto pb-2" data-test="horizons">
        <div class="min-w-[40rem] space-y-5">
            <div class="grid grid-cols-3 gap-3">
                <div v-for="h in HORIZONS" :key="h" class="px-2">
                    <p class="flex items-baseline justify-between gap-2">
                        <span class="font-medium">{{
                            $t(`product:horizon.${h}`)
                        }}</span>
                        <span
                            class="text-sm text-muted-foreground tabular-nums"
                            :data-test="`total-${h}`"
                            >{{ formatPlain(total(h)) }}</span
                        >
                    </p>
                    <p class="text-xs text-muted-foreground">
                        {{ $t(`product:horizon.${h}_hint`) }}
                    </p>
                </div>
            </div>
            <section
                v-for="lane in rows"
                :key="lane.id"
                :aria-label="lane.name || $t('product:roadmap.title')"
                class="space-y-2"
                :data-test="`lane-${lane.id}`"
            >
                <h2 v-if="lane.name" class="px-2 text-sm">
                    <bdi>{{ lane.name }}</bdi>
                </h2>
                <div class="grid grid-cols-3 gap-3">
                    <section
                        v-for="h in HORIZONS"
                        :key="h"
                        :aria-label="$t(`product:horizon.${h}`)"
                        class="min-h-16 min-w-0 rounded-lg border bg-muted/40 p-2"
                        :class="
                            over === `${lane.id}|${h}` && 'ring-2 ring-ring'
                        "
                        :data-cell="`${lane.id}|${h}`"
                        @dragover.prevent="mark(`${lane.id}|${h}`)"
                        @dragleave="over = null"
                        @drop.prevent="drop(`${lane.id}|${h}`, null)"
                    >
                        <ul class="space-y-2">
                            <li
                                v-for="i in cell(lane, h)"
                                :key="i.id"
                                class="space-y-2 rounded-md border bg-card p-3 text-sm"
                                :class="[
                                    editable(i) &&
                                        'pointer-coarse:select-none pointer-coarse:[-webkit-touch-callout:none]',
                                    dragged?.card.id === i.id && 'opacity-60',
                                ]"
                                :draggable="editable(i)"
                                :data-card="`${lane.id}|${i.id}`"
                                :data-test="`card-${i.id}`"
                                @dragstart="
                                    touch.holding()
                                        ? $event.preventDefault()
                                        : (dragged = { card: i, lane: lane.id })
                                "
                                @dragend="dragged = null"
                                @drop.prevent.stop="
                                    drop(`${lane.id}|${h}`, i.id)
                                "
                                @touchstart.passive="
                                    editable(i) &&
                                    touch.begin($event, `${lane.id}|${i.id}`)
                                "
                                @touchmove="touch.move($event)"
                                @touchend="touch.end($event)"
                                @touchcancel="
                                    touch.cancel();
                                    dragged = null;
                                "
                                @contextmenu="
                                    touch.holding() && $event.preventDefault()
                                "
                            >
                                <p
                                    v-if="several && lanes !== 'product'"
                                    class="flex items-center gap-1.5 text-xs text-muted-foreground"
                                >
                                    <span
                                        class="size-2 rounded-full"
                                        :class="COLORS[i.product.color]"
                                        aria-hidden="true"
                                    ></span>
                                    <bdi>{{ i.product.name }}</bdi>
                                </p>
                                <Link
                                    :href="
                                        InitiativeController.initiative.url([
                                            i.product.id,
                                            i.id,
                                        ])
                                    "
                                    class="block font-medium break-words underline-offset-4 hover:underline"
                                    draggable="false"
                                    ><bdi>{{ i.title }}</bdi></Link
                                >
                                <p
                                    v-if="i.hint"
                                    class="flex items-start gap-1.5 text-xs font-medium"
                                    :data-test="`hint-${i.id}`"
                                >
                                    <CalendarClock
                                        class="mt-0.5 size-3.5 shrink-0"
                                        aria-hidden="true"
                                    />{{
                                        $t(`product:roadmap.hint.${i.hint}`, {
                                            day: formatDay(
                                                (i.hint === 'ended'
                                                    ? i.ends_on
                                                    : i.starts_on) ?? '',
                                            ),
                                        })
                                    }}
                                </p>
                                <ProgressBar :progress="i.progress" />
                                <MoveMenu
                                    v-if="editable(i)"
                                    :text="$t('product:roadmap.move')"
                                    :label="
                                        $t('product:roadmap.move_of', {
                                            name: i.title,
                                        })
                                    "
                                    :options="options(i, cell(lane, h))"
                                    @choose="choose(i, cell(lane, h), $event)"
                                />
                            </li>
                        </ul>
                    </section>
                </div>
            </section>
        </div>
    </div>
</template>
