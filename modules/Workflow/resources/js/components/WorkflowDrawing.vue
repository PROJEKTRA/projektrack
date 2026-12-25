<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { computed, ref, useId } from 'vue';
import { boxAt, layout } from '../workflow';
import type { Status, Transition } from '../workflow';
import { noteKeys } from '@/lib/shortcuts';

const props = defineProps<{
    statuses: Status[];
    transitions: Transition[];
    editable: boolean;
}>();
const emit = defineEmits<{
    /** Where every status stands now, by its key. */
    place: [places: Record<string, { x: number; y: number }>];
    connect: [from: string, to: string];
}>();

const GRID = 10;
/** The server takes no place beyond. */
const FAR = 7000;
const drawing = computed(() => layout(props.statuses, props.transitions));
const arrow = useId();
const help = useId();
const svg = ref<SVGSVGElement | null>(null);
const view = computed(() => {
    // Room to the right and below to move into.
    const room = props.editable ? 80 : 8;

    return {
        x: -4,
        y: -drawing.value.top - 8,
        width: drawing.value.right + 4 + room,
        height: drawing.value.top + drawing.value.bottom + 8 + room,
    };
});

const held = ref<{
    key: string;
    x: number;
    y: number;
    left: number;
    up: number;
    moved: boolean;
} | null>(null);
const line = ref<{ from: string; x: number; y: number } | null>(null);
const start = computed(() =>
    drawing.value.boxes.find((b) => b.key === line.value?.from),
);

const onGrid = (n: number) =>
    Math.min(FAR, Math.max(0, Math.round(n / GRID) * GRID));

/** The first move gives every status a place, so that the others stay where they are seen. */
function put(key: string, x: number, y: number): void {
    emit(
        'place',
        Object.fromEntries(
            drawing.value.boxes.map((b) => [
                b.key,
                b.key === key
                    ? { x: onGrid(x), y: onGrid(y) }
                    : { x: onGrid(b.x), y: onGrid(b.y + drawing.value.top) },
            ]),
        ),
    );
}

function point(e: PointerEvent): { x: number; y: number } {
    const box = svg.value?.getBoundingClientRect();

    return {
        x: e.clientX - (box?.left ?? 0) + view.value.x,
        y: e.clientY - (box?.top ?? 0) + view.value.y,
    };
}

function grab(e: PointerEvent, key: string): void {
    const box = drawing.value.boxes.find((b) => b.key === key);

    if (!props.editable || e.button !== 0 || !box) {
        return;
    }

    svg.value?.setPointerCapture(e.pointerId);
    held.value = {
        key,
        x: e.clientX,
        y: e.clientY,
        left: box.x,
        up: box.y + drawing.value.top,
        moved: false,
    };
}

/** The finger moves the status and not the page. "touch-action" on a shape is not kept by the browsers. */
function hold(e: TouchEvent): void {
    if (props.editable && e.cancelable) {
        e.preventDefault();
    }
}

function draw(e: PointerEvent, from: string): void {
    if (e.button === 0) {
        svg.value?.setPointerCapture(e.pointerId);
        line.value = { from, ...point(e) };
    }
}

function move(e: PointerEvent): void {
    if (line.value) {
        Object.assign(line.value, point(e));
    }

    const box = held.value;

    if (!box) {
        return;
    }

    const x = e.clientX - box.x;
    const y = e.clientY - box.y;

    // A tap or a click with a shaking hand moves nothing.
    if (box.moved || Math.hypot(x, y) > 4) {
        box.moved = true;
        put(box.key, box.left + x, box.up + y);
    }
}

function drop(e: PointerEvent): void {
    held.value = null;
    const from = line.value?.from;
    line.value = null;

    if (from !== undefined) {
        const at = point(e);
        const to = boxAt(drawing.value.boxes, at.x, at.y);

        if (to && to.key !== from) {
            emit('connect', from, to.key);
        }
    }
}

function cancel(): void {
    held.value = null;
    line.value = null;
}

const ARROWS: Record<string, [number, number]> = {
    ArrowLeft: [-GRID, 0],
    ArrowRight: [GRID, 0],
    ArrowUp: [0, -GRID],
    ArrowDown: [0, GRID],
};

noteKeys([
    {
        keys: ['↑', '↓', '←', '→'],
        text: 'workflow:keys.move',
        on: () => props.editable && drawing.value.boxes.length > 0,
    },
]);

function nudge(e: KeyboardEvent, key: string): void {
    const by = ARROWS[e.key];
    const box = drawing.value.boxes.find((b) => b.key === key);

    if (props.editable && by && box) {
        e.preventDefault();
        put(key, box.x + by[0], box.y + drawing.value.top + by[1]);
    }
}
</script>

<template>
    <div class="space-y-2">
        <p v-if="editable" :id="help" class="text-sm text-muted-foreground">
            {{ $t('workflow:drawing_help') }}
        </p>
        <!-- The drawing grows to the right, also in a language that is written to the left. -->
        <div class="overflow-x-auto rounded-lg border p-4" dir="ltr">
            <svg
                ref="svg"
                :viewBox="`${view.x} ${view.y} ${view.width} ${view.height}`"
                :width="view.width"
                :height="view.height"
                :role="editable ? 'group' : undefined"
                :aria-label="editable ? $t('workflow:diagram') : undefined"
                :aria-hidden="editable ? undefined : 'true'"
                class="max-w-none"
                @pointermove="move"
                @pointerup="drop"
                @pointercancel="cancel"
            >
                <defs>
                    <marker
                        :id="arrow"
                        viewBox="0 0 8 8"
                        refX="6"
                        refY="4"
                        markerWidth="7"
                        markerHeight="7"
                        orient="auto"
                    >
                        <path
                            d="M0 0 L8 4 L0 8 z"
                            class="fill-muted-foreground"
                        />
                    </marker>
                </defs>
                <path
                    v-for="a in drawing.arcs"
                    :key="a.key"
                    :d="a.path"
                    class="fill-none stroke-muted-foreground"
                    :marker-end="`url(#${arrow})`"
                />
                <g
                    v-for="b in drawing.boxes"
                    :key="b.key"
                    :data-test="`box-${b.key}`"
                    :tabindex="editable ? 0 : undefined"
                    :role="editable ? 'img' : undefined"
                    :aria-label="editable ? b.name : undefined"
                    :aria-describedby="editable ? help : undefined"
                    class="group outline-none"
                    :class="editable ? 'cursor-move' : ''"
                    @pointerdown="grab($event, b.key)"
                    @touchstart="hold"
                    @keydown="nudge($event, b.key)"
                >
                    <rect
                        :x="b.x"
                        :y="b.y"
                        :width="drawing.boxWidth"
                        :height="drawing.boxHeight"
                        rx="8"
                        class="group-focus-visible:stroke-ring group-focus-visible:stroke-3"
                        :class="
                            b.category === 'done'
                                ? 'fill-primary/20 stroke-primary'
                                : b.category === 'in_progress'
                                  ? 'fill-accent stroke-border'
                                  : 'fill-muted stroke-border'
                        "
                        :stroke-dasharray="b.everywhere ? '4 3' : undefined"
                    />
                    <text
                        :x="b.x + drawing.boxWidth / 2"
                        :y="b.y + drawing.boxHeight / 2 + 5"
                        text-anchor="middle"
                        class="pointer-events-none fill-foreground text-sm select-none"
                    >
                        {{
                            b.name.length > 17
                                ? `${b.name.slice(0, 16)}…`
                                : b.name
                        }}
                    </text>
                    <g
                        v-if="editable"
                        :data-test="`edge-${b.key}`"
                        class="cursor-crosshair"
                        @pointerdown.stop="draw($event, b.key)"
                    >
                        <circle
                            :cx="b.x + drawing.boxWidth"
                            :cy="b.y + drawing.boxHeight / 2"
                            r="22"
                            class="fill-transparent"
                        />
                        <circle
                            :cx="b.x + drawing.boxWidth"
                            :cy="b.y + drawing.boxHeight / 2"
                            r="6"
                            class="fill-background stroke-primary stroke-2"
                        />
                    </g>
                </g>
                <line
                    v-if="line && start"
                    :x1="start.x + drawing.boxWidth"
                    :y1="start.y + drawing.boxHeight / 2"
                    :x2="line.x"
                    :y2="line.y"
                    class="pointer-events-none stroke-primary stroke-2"
                />
            </svg>
        </div>
    </div>
</template>
