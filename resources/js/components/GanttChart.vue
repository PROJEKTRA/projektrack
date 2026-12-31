<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronDown, ChevronRight, Diamond, Folder } from '@lucide/vue';
import { useDirection } from 'reka-ui';
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { Input } from '@/components/ui/input';
import {
    formatDay,
    formatMonth,
    formatNumber,
    formatPlain,
} from '@/i18n/formats';
import { t } from '@/i18n/strings';
import type {
    LinkKind,
    Place,
    PlanItem,
    PlanLink,
    PlanRow,
    Tick,
    Zoom,
} from '@/lib/gantt';
import {
    bends,
    dayNumber,
    dayText,
    frame,
    SCALE,
    ticks,
    treeRows,
    weekday,
} from '@/lib/gantt';
import { picture } from '@/lib/ganttPicture';
import { noteKeys } from '@/lib/shortcuts';

/**
 * Bars over time (PRD-GANTT-01, PRD-GANTT-06). Bars are moved with the mouse,
 * with the arrow keys or by the dates beside them; dots at their ends draw
 * dependencies.
 */
const props = withDefaults(
    defineProps<{
        items: PlanItem[];
        links?: PlanLink[];
        zoom: Zoom;
        today: string;
        linkable?: boolean;
        label: string;
        /** How far an arrow key moves a bar. By a month it moves only after Enter, and says where it stands. */
        step?: 'day' | 'month';
    }>(),
    { links: () => [], linkable: false, step: 'day' },
);
const emit = defineEmits<{
    plan: [item: PlanItem, start: string | null, end: string | null];
    link: [from: string, to: string, kind: LinkKind];
    open: [item: PlanItem];
}>();

const ROW = 36;
const direction = useDirection();
const rtl = computed(() => direction.value === 'rtl');
const scale = computed(() => SCALE[props.zoom]);
const closed = reactive(new Set<string>());
const rows = computed<PlanRow[]>(() => treeRows(props.items, closed));

// What somebody holds: the bar follows, and is sent when it is let go.
const held = ref<{
    item: PlanItem;
    how: 'move' | 'start' | 'end';
    x: number;
    from: number;
    to: number;
} | null>(null);
const drawing = ref<{
    item: PlanItem;
    side: 'S' | 'F';
    x: number;
    y: number;
} | null>(null);

// Where a bar was let go: it stays there until the answer is here.
const sent = ref<{ key: string; from: number; to: number } | null>(null);
watch(
    () => props.items,
    () => (sent.value = null),
);
// Moved with the keys and not confirmed yet.
const pending = ref<{ item: PlanItem; from: number; to: number } | null>(null);
const said = ref('');

const range = computed(() => frame(props.items, props.today, props.zoom));
const columns = computed(() =>
    ticks(range.value.first, range.value.last, props.zoom),
);
const width = computed(
    () => (range.value.last - range.value.first + 1) * scale.value,
);
const height = computed(() => rows.value.length * ROW);
/** A place from the start of the time, as one from the left. */
const m = (x: number): number => (rtl.value ? width.value - x : x);
const at = (day: number): number => (day - range.value.first) * scale.value;
const nowAt = computed(() => at(dayNumber(props.today)) + scale.value / 2);
const weekends = computed(() =>
    scale.value < 10
        ? []
        : Array.from(
              { length: range.value.last - range.value.first + 1 },
              (_, i) => range.value.first + i,
          ).filter((d) => weekday(d) === 5),
);

type Bar = Place & { row: PlanRow; from: number; to: number };
const bars = computed<Bar[]>(() =>
    rows.value.flatMap((row, i) => {
        const { item } = row;

        if (item.from === null || item.to === null) {
            return [];
        }

        const mine =
            held.value?.item.key === item.key
                ? held.value
                : pending.value?.item.key === item.key
                  ? pending.value
                  : sent.value?.key === item.key
                    ? sent.value
                    : null;
        const from = mine?.from ?? dayNumber(item.from);
        const to = mine?.to ?? dayNumber(item.to);
        const y = i * ROW + ROW / 2;

        if (item.type === 'milestone') {
            const x = at(to) + scale.value / 2;

            return [{ row, from: to, to, start: x, end: x, y }];
        }

        return [
            {
                row,
                from,
                to,
                start: at(from),
                end: Math.max(at(to + 1), at(from) + 4),
                y,
            },
        ];
    }),
);
const arrows = computed(() => {
    const places = new Map(bars.value.map((b) => [b.row.item.key, b]));

    return props.links.flatMap((link) => {
        const from = places.get(link.from);
        const to = places.get(link.to);

        if (!from || !to) {
            return [];
        }

        const { points, into } = bends(from, to, link.kind, ROW);
        const [x, y] = points.at(-1) ?? [0, 0];

        return [
            {
                link,
                line: points.map(([px, py]) => `${m(px)},${py}`).join(' '),
                tip: `${m(x)},${y} ${m(x - 7 * into)},${y - 4} ${m(x - 7 * into)},${y + 4}`,
            },
        ];
    });
});

function title(tick: Tick): string {
    const day = dayText(tick.day);

    switch (tick.unit) {
        case 'day':
            return formatPlain(Number(day.slice(8)));
        case 'week':
            return formatDay(day);
        case 'month':
            return props.zoom === 'month' || props.zoom === 'quarter'
                ? String(Number(day.slice(5, 7)))
                : formatMonth(day.slice(0, 7));
        case 'quarter':
            return t('core:gantt.quarter', {
                n: Math.floor(Number(day.slice(5, 7)) / 3.1) + 1,
            });
        default:
            return day.slice(0, 4);
    }
}

function days(item: PlanItem, from: number, to: number): string {
    return item.type === 'milestone'
        ? formatDay(dayText(to))
        : t('core:gantt.days', {
              from: formatDay(dayText(from)),
              to: formatDay(dayText(to)),
          });
}

function grab(e: PointerEvent, bar: Bar, how: 'move' | 'start' | 'end'): void {
    if (!bar.row.item.editable || bar.row.item.summary || e.button !== 0) {
        return;
    }

    (e.currentTarget as Element).setPointerCapture(e.pointerId);
    held.value = {
        item: bar.row.item,
        how,
        x: e.clientX,
        from: bar.from,
        to: bar.to,
    };
}

/** The finger moves the bar and not the page. "touch-action" on a shape is not kept by the browsers. */
function hold(e: TouchEvent, bar: Bar): void {
    if (bar.row.item.editable && !bar.row.item.summary && e.cancelable) {
        e.preventDefault();
    }
}

function shifted(
    item: PlanItem,
    how: 'move' | 'start' | 'end',
    by: number,
): { from: number; to: number } {
    const from = dayNumber(item.from ?? props.today);
    const to = dayNumber(item.to ?? props.today);

    return {
        from:
            how === 'end'
                ? from
                : Math.min(from + by, how === 'move' ? from + by : to),
        to:
            how === 'start'
                ? to
                : Math.max(to + by, how === 'move' ? to + by : from),
    };
}

function drag(e: PointerEvent): void {
    if (held.value) {
        const by =
            Math.round((e.clientX - held.value.x) / scale.value) *
            (rtl.value ? -1 : 1);
        Object.assign(held.value, shifted(held.value.item, held.value.how, by));
    }

    if (drawing.value && body.value) {
        const box = body.value.getBoundingClientRect();
        drawing.value.x = e.clientX - box.left;
        drawing.value.y = e.clientY - box.top;
    }
}

function send(item: PlanItem, from: number, to: number): void {
    if (dayText(from) === item.from && dayText(to) === item.to) {
        return;
    }

    sent.value = { key: item.key, from, to };
    // One day alone stays alone: a task with only a due date gets no start.
    const one = item.start === null || item.end === null;
    emit(
        'plan',
        item,
        item.start === null && from === to && one ? null : dayText(from),
        item.end === null && from === to && one ? null : dayText(to),
    );
}

function drop(): void {
    if (held.value) {
        send(held.value.item, held.value.from, held.value.to);
        held.value = null;
    }
}

const movable = () =>
    bars.value.some((b) => b.row.item.editable && !b.row.item.summary);
noteKeys([
    {
        keys: ['←', '→'],
        text:
            props.step === 'month'
                ? 'core:keys.gantt_month'
                : 'core:keys.gantt_move',
        on: movable,
    },
    { keys: ['Shift', '←', '→'], text: 'core:keys.gantt_end', on: movable },
]);

/** The same day of another month, or its last one. */
function monthOn(day: number, by: number): number {
    const at = new Date(day * 86400000);
    const last = new Date(
        Date.UTC(at.getUTCFullYear(), at.getUTCMonth() + by + 1, 0),
    );

    return (
        Date.UTC(
            last.getUTCFullYear(),
            last.getUTCMonth(),
            Math.min(at.getUTCDate(), last.getUTCDate()),
        ) / 86400000
    );
}

/** Moves by a month and waits: Enter keeps it, Escape takes it back. */
function nudgeMonth(e: KeyboardEvent, bar: Bar, by: number): void {
    const { item } = bar.row;
    const now = pending.value?.item.key === item.key ? pending.value : null;

    if (e.key === 'Enter' && now) {
        e.preventDefault();
        pending.value = null;
        said.value = t('core:gantt.kept', {
            name: item.name,
            days: days(item, now.from, now.to),
        });
        send(item, now.from, now.to);
    } else if (e.key === 'Escape' && now) {
        e.preventDefault();
        letGo();
        said.value = t('core:gantt.back', { name: item.name });
    } else if (by) {
        e.preventDefault();
        const to = monthOn(bar.to, by);
        const from = e.shiftKey ? bar.from : monthOn(bar.from, by);
        pending.value = { item, from, to: Math.max(from, to) };
        said.value = t('core:gantt.moved', {
            name: item.name,
            days: days(item, from, Math.max(from, to)),
        });
    }
}

function letGo(): void {
    pending.value = null;
}

function nudge(e: KeyboardEvent, bar: Bar): void {
    const step = { ArrowRight: 1, ArrowLeft: -1 }[e.key];

    if (
        props.step === 'month' &&
        bar.row.item.editable &&
        !bar.row.item.summary
    ) {
        nudgeMonth(e, bar, (step ?? 0) * (rtl.value ? -1 : 1));

        return;
    }

    if (!step || !bar.row.item.editable || bar.row.item.summary) {
        return;
    }

    e.preventDefault();
    const next = shifted(
        bar.row.item,
        e.shiftKey && bar.row.item.type !== 'milestone' ? 'end' : 'move',
        step * (rtl.value ? -1 : 1),
    );
    send(bar.row.item, next.from, next.to);
}

function draw(e: PointerEvent, bar: Bar, side: 'S' | 'F'): void {
    (e.currentTarget as Element).setPointerCapture(e.pointerId);
    drawing.value = { item: bar.row.item, side, x: 0, y: 0 };
    drag(e);
}

/** Dropped on the first half of a bar means its start, on the second its end. */
function connect(e: PointerEvent): void {
    const from = drawing.value;
    drawing.value = null;

    if (!from || !body.value) {
        return;
    }

    const box = body.value.getBoundingClientRect();
    const x = m(e.clientX - box.left);
    const y = e.clientY - box.top;
    const bar = bars.value.find(
        (b) =>
            Math.abs(b.y - y) < ROW / 2 && x > b.start - 12 && x < b.end + 12,
    );

    if (bar && bar.row.item.key !== from.item.key) {
        const side = x > (bar.start + bar.end) / 2 && bar.start < bar.end;
        emit(
            'link',
            from.item.key,
            bar.row.item.key,
            `${from.side}${side ? 'F' : 'S'}` as LinkKind,
        );
    }
}

function type(item: PlanItem, field: 'start' | 'end', e: Event): void {
    const value = (e.target as HTMLInputElement).dataset.day || null;

    if (value !== item[field]) {
        emit(
            'plan',
            item,
            field === 'start' ? value : item.start,
            field === 'end' ? value : item.end,
        );
    }
}

function fold(key: string): void {
    if (!closed.delete(key)) {
        closed.add(key);
    }
}

const scroller = ref<HTMLElement | null>(null);
const body = ref<SVGSVGElement | null>(null);

function toToday(): void {
    if (scroller.value) {
        scroller.value.scrollLeft =
            Math.max(0, nowAt.value - 150) * (rtl.value ? -1 : 1);
    }
}

onMounted(toToday);
watch(() => props.zoom, toToday, { flush: 'post' });
// When the time begins on another day, what one looks at stays where it is.
watch(
    () => range.value.first,
    (now, before) => {
        if (scroller.value) {
            scroller.value.scrollLeft +=
                (before - now) * scale.value * (rtl.value ? -1 : 1);
        }
    },
    { flush: 'post' },
);

defineExpose({
    toToday,
    closeAll: (): void =>
        rows.value.forEach((r) => r.parent && closed.add(r.item.key)),
    openAll: (): void => closed.clear(),
    png: (name: string): Promise<Blob | null> =>
        picture({
            title: name,
            rows: rows.value,
            links: props.links,
            ...range.value,
            scale: scale.value,
            ...columns.value,
            label: title,
            today: props.today,
            rtl: rtl.value,
        }),
});

const DATE =
    'w-32 [&_input]:h-7 [&_input]:border-transparent [&_input]:ps-1 [&_input]:pe-8 [&_input]:text-xs [&_input]:shadow-none [&_input]:hover:border-input [&_input]:focus:border-input';
</script>

<template>
    <div
        ref="scroller"
        class="relative max-h-[75vh] overflow-auto rounded-lg border"
        data-test="gantt"
    >
        <p
            v-if="step === 'month'"
            class="sr-only"
            role="status"
            data-test="gantt-said"
        >
            {{ said }}
        </p>
        <div class="flex w-max min-w-full">
            <table
                class="sticky start-0 z-20 border-e bg-background text-sm"
                :aria-label="label"
            >
                <thead>
                    <tr class="sticky top-0 z-10 h-12 bg-background">
                        <th
                            scope="col"
                            class="border-b px-3 text-start font-medium"
                        >
                            {{ $t('core:gantt.name') }}
                        </th>
                        <th
                            v-for="f in ['start', 'end']"
                            :key="f"
                            scope="col"
                            class="hidden border-b px-2 text-start font-medium xl:table-cell"
                        >
                            {{ $t(`core:gantt.${f}`) }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="r in rows"
                        :key="r.item.key"
                        class="h-9 border-b border-border/60"
                    >
                        <td class="p-0 ps-2">
                            <div
                                class="flex h-[35px] w-40 items-center gap-1 sm:w-72"
                                :style="{
                                    paddingInlineStart: `${Math.min(r.depth, 8) * 14}px`,
                                }"
                            >
                                <button
                                    v-if="r.parent"
                                    type="button"
                                    class="shrink-0 rounded p-1 hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
                                    :aria-expanded="!closed.has(r.item.key)"
                                    :aria-label="
                                        $t('core:gantt.fold', {
                                            name: r.item.name,
                                        })
                                    "
                                    @click="fold(r.item.key)"
                                >
                                    <ChevronRight
                                        v-if="closed.has(r.item.key)"
                                        class="size-4"
                                        aria-hidden="true"
                                    />
                                    <ChevronDown
                                        v-else
                                        class="size-4"
                                        aria-hidden="true"
                                    />
                                </button>
                                <span v-else class="w-6 shrink-0" />
                                <Folder
                                    v-if="r.item.type === 'package'"
                                    class="size-3.5 shrink-0 text-muted-foreground"
                                    aria-hidden="true"
                                />
                                <Diamond
                                    v-else-if="r.item.type === 'milestone'"
                                    class="size-3.5 shrink-0 text-muted-foreground"
                                    aria-hidden="true"
                                />
                                <component
                                    :is="
                                        r.item.href
                                            ? Link
                                            : r.item.editable
                                              ? 'button'
                                              : 'span'
                                    "
                                    :href="r.item.href ?? undefined"
                                    :type="
                                        r.item.href || !r.item.editable
                                            ? undefined
                                            : 'button'
                                    "
                                    class="truncate rounded text-start focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
                                    :class="[
                                        r.item.done
                                            ? 'text-muted-foreground line-through'
                                            : '',
                                        r.item.type === 'package'
                                            ? 'font-medium'
                                            : '',
                                        r.item.href || r.item.editable
                                            ? 'hover:underline'
                                            : '',
                                    ]"
                                    :title="r.item.name"
                                    @click="
                                        !r.item.href &&
                                        r.item.editable &&
                                        emit('open', r.item)
                                    "
                                    ><bdi
                                        v-if="r.item.code"
                                        class="me-1 text-muted-foreground"
                                        >{{ r.item.code }}</bdi
                                    >
                                    <bdi>{{ r.item.name }}</bdi></component
                                >
                                <span
                                    v-if="r.item.percent"
                                    class="ms-auto shrink-0 ps-1 text-xs text-muted-foreground tabular-nums"
                                    ><bdi
                                        >{{
                                            formatNumber(r.item.percent)
                                        }} %</bdi
                                    ></span
                                >
                            </div>
                        </td>
                        <td
                            v-for="f in ['start', 'end'] as const"
                            :key="f"
                            class="hidden px-1 xl:table-cell"
                        >
                            <Input
                                v-if="
                                    f === 'end' || r.item.type !== 'milestone'
                                "
                                type="date"
                                :class="DATE"
                                :model-value="r.item[f] ?? ''"
                                :disabled="!r.item.editable"
                                :aria-label="
                                    $t(`core:gantt.${f}_of`, {
                                        name: r.item.name,
                                    })
                                "
                                @change="type(r.item, f, $event)"
                            />
                        </td>
                    </tr>
                </tbody>
            </table>

            <div class="relative" :style="{ width: `${width}px` }">
                <svg
                    class="sticky top-0 z-10 block border-b bg-background"
                    :width="width"
                    height="48"
                    aria-hidden="true"
                >
                    <g
                        v-for="(list, i) in [columns.head, columns.columns]"
                        :key="i"
                    >
                        <g v-for="tick in list" :key="tick.day">
                            <line
                                :x1="m(at(tick.day))"
                                :x2="m(at(tick.day))"
                                :y1="i * 24"
                                :y2="(i + 1) * 24"
                                class="stroke-border"
                            />
                            <text
                                v-if="tick.days * scale > 18"
                                :x="m(at(tick.day) + 4)"
                                :y="i * 24 + 16"
                                class="fill-muted-foreground text-xs"
                                text-anchor="start"
                            >
                                {{ title(tick) }}
                            </text>
                        </g>
                    </g>
                </svg>
                <svg
                    ref="body"
                    class="block touch-pan-x touch-pan-y"
                    :width="width"
                    :height="height"
                    role="group"
                    :aria-label="label"
                    @pointermove="drag"
                    @pointerup="drop"
                    @pointercancel="held = null"
                >
                    <rect
                        v-for="d in weekends"
                        :key="`w${d}`"
                        :x="m(rtl ? at(d + 2) : at(d))"
                        y="0"
                        :width="2 * scale"
                        :height="height"
                        class="fill-muted/60"
                    />
                    <line
                        v-for="tick in columns.columns"
                        :key="`c${tick.day}`"
                        :x1="m(at(tick.day))"
                        :x2="m(at(tick.day))"
                        y1="0"
                        :y2="height"
                        class="stroke-border/50"
                    />
                    <line
                        v-for="(r, i) in rows"
                        :key="`r${r.item.key}`"
                        x1="0"
                        :x2="width"
                        :y1="(i + 1) * ROW - 0.5"
                        :y2="(i + 1) * ROW - 0.5"
                        class="stroke-border/60"
                    />
                    <line
                        :x1="m(nowAt)"
                        :x2="m(nowAt)"
                        y1="0"
                        :y2="height"
                        class="stroke-danger"
                        stroke-width="1.5"
                        data-test="today"
                    />
                    <g v-for="a in arrows" :key="a.link.id">
                        <polyline
                            :points="a.line"
                            fill="none"
                            stroke-width="1.5"
                            :stroke-dasharray="a.link.late ? '4 3' : undefined"
                            :class="
                                a.link.late
                                    ? 'stroke-danger'
                                    : 'stroke-muted-foreground'
                            "
                        />
                        <polygon
                            :points="a.tip"
                            :class="
                                a.link.late
                                    ? 'fill-danger'
                                    : 'fill-muted-foreground'
                            "
                        />
                    </g>
                    <g
                        v-for="b in bars"
                        :key="b.row.item.key"
                        class="group outline-hidden"
                        tabindex="0"
                        role="img"
                        :aria-label="`${b.row.item.name}, ${days(b.row.item, b.from, b.to)}`"
                        :data-test="`bar-${b.row.item.key}`"
                        @keydown="nudge($event, b)"
                        @blur="letGo"
                        @touchstart="hold($event, b)"
                    >
                        <title>
                            {{
                                `${b.row.item.name}, ${days(b.row.item, b.from, b.to)}`
                            }}
                        </title>
                        <polygon
                            v-if="b.row.item.type === 'milestone'"
                            :points="`${m(b.start)},${b.y - 9} ${m(b.start) + 9},${b.y} ${m(b.start)},${b.y + 9} ${m(b.start) - 9},${b.y}`"
                            class="touch-none group-focus-visible:stroke-ring group-focus-visible:stroke-2"
                            :class="[
                                b.row.item.done
                                    ? 'fill-success-solid'
                                    : 'fill-warning-solid',
                                b.row.item.editable ? 'cursor-grab' : '',
                            ]"
                            @pointerdown="grab($event, b, 'move')"
                        />
                        <rect
                            v-else-if="b.row.item.summary"
                            :x="m(rtl ? b.end : b.start)"
                            :y="b.y - 4"
                            :width="b.end - b.start"
                            height="8"
                            rx="2"
                            class="fill-muted-foreground group-focus-visible:stroke-ring group-focus-visible:stroke-2"
                        />
                        <template v-else>
                            <rect
                                :x="m(rtl ? b.end : b.start)"
                                :y="b.y - 10"
                                :width="b.end - b.start"
                                height="20"
                                rx="4"
                                class="touch-none group-focus-visible:stroke-ring group-focus-visible:stroke-2"
                                :class="[
                                    b.row.item.done
                                        ? 'fill-success-solid'
                                        : b.row.item.type === 'package'
                                          ? 'fill-[#0e285c] dark:fill-[#8fb4ff]'
                                          : 'fill-[#257de0] dark:fill-[#338ced]',
                                    b.row.item.editable ? 'cursor-grab' : '',
                                ]"
                                @pointerdown="grab($event, b, 'move')"
                            />
                            <template v-if="b.row.item.editable">
                                <rect
                                    v-for="side in ['start', 'end'] as const"
                                    :key="side"
                                    :x="m(b[side]) - 4"
                                    :y="b.y - 10"
                                    width="8"
                                    height="20"
                                    fill="transparent"
                                    class="cursor-ew-resize touch-none"
                                    :data-test="`${side}-${b.row.item.key}`"
                                    @pointerdown.stop="grab($event, b, side)"
                                />
                            </template>
                        </template>
                        <template v-if="linkable && !held">
                            <circle
                                v-for="side in b.start === b.end
                                    ? (['F'] as const)
                                    : (['S', 'F'] as const)"
                                :key="side"
                                :cx="
                                    m(
                                        side === 'S'
                                            ? b.start - 10
                                            : b.end +
                                                  (b.start === b.end ? 16 : 10),
                                    )
                                "
                                :cy="b.y"
                                r="5"
                                class="cursor-crosshair touch-none fill-background stroke-muted-foreground opacity-0 group-hover:opacity-100 group-focus-visible:opacity-100 pointer-coarse:opacity-100"
                                :data-test="`dot-${side}-${b.row.item.key}`"
                                @pointerdown.stop="draw($event, b, side)"
                                @pointerup.stop="connect"
                            />
                        </template>
                    </g>
                    <line
                        v-if="drawing"
                        :x1="
                            m(
                                bars.find(
                                    (b) => b.row.item.key === drawing?.item.key,
                                )?.[drawing.side === 'S' ? 'start' : 'end'] ??
                                    0,
                            )
                        "
                        :y1="
                            bars.find(
                                (b) => b.row.item.key === drawing?.item.key,
                            )?.y ?? 0
                        "
                        :x2="drawing.x"
                        :y2="drawing.y"
                        class="pointer-events-none stroke-primary"
                        stroke-width="2"
                        stroke-dasharray="4 3"
                    />
                </svg>
            </div>
        </div>
    </div>
</template>
