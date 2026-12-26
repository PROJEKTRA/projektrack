<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { CalendarDays } from '@lucide/vue';
import {
    PopoverAnchor,
    PopoverContent,
    PopoverPortal,
    PopoverRoot,
    PopoverTrigger,
} from 'reka-ui';
import {
    computed,
    defineAsyncComponent,
    nextTick,
    ref,
    useAttrs,
    useId,
    watch,
} from 'vue';
import type { HTMLAttributes, InputHTMLAttributes } from 'vue';
import { t } from '@/i18n/strings';
import { dayPattern, parseDay } from '@/i18n/dates';
import { formatDay } from '@/i18n/formats';
import { cn } from '@/lib/utils';

/*
 * A day in the format and calendar of the person (S-1807), typed or chosen.
 * Outside it is always Y-m-d. Every field of the kind "date" ends here through Input.
 */
const DateCalendar = defineAsyncComponent(() => import('./DateCalendar.vue'));

defineOptions({ inheritAttrs: false });

const props = defineProps<{
    min?: string;
    max?: string;
    disabled?: boolean;
    class?: HTMLAttributes['class'];
}>();
// Named, so that a field does not close while its calendar is open and a page hears only of days understood.
const emit = defineEmits<{
    blur: [event: FocusEvent];
    change: [event: Event];
}>();
const day = defineModel<string>({ default: '' });

const attrs = useAttrs();
const others = computed((): InputHTMLAttributes => ({
    ...attrs,
    type: 'text',
}));
const hint = useId();
const input = ref<HTMLInputElement | null>(null);
const open = ref(false);

const written = (value: string): string =>
    /^\d{4}-\d{2}-\d{2}$/.test(value) ? formatDay(value) : '';
const text = ref(written(day.value));
const problem = ref('');

const pattern = computed(() =>
    dayPattern({
        d: t('core:date.day'),
        m: t('core:date.month'),
        y: t('core:date.year'),
    }),
);

/** The last day this field passed on: what comes back is no change from outside. */
let passed = day.value;

watch(day, (value) => {
    if (value === passed) {
        return;
    }

    passed = value;

    // The page put a usual day in place of the unfinished one: what is being written stays, and the form stays blocked.
    if (
        input.value &&
        document.activeElement === input.value &&
        (text.value.trim() === '' || !input.value.validity.valid)
    ) {
        return;
    }

    text.value = written(value);
    tell('');
});

function tell(message: string): void {
    problem.value = message;
    // Also keeps a form from being sent with a day nobody understood.
    input.value?.setCustomValidity(message);
}

function pass(value: string): void {
    passed = value;
    day.value = value;

    // For who listens to "change" and has no model.
    if (input.value) {
        input.value.dataset.day = value;
    }
}

function wrong(value: string | null): string {
    if (value === null) {
        return t('core:date.invalid', { pattern: pattern.value });
    }

    if (props.min && value < props.min) {
        return t('core:date.too_early', { day: formatDay(props.min) });
    }

    return props.max && value > props.max
        ? t('core:date.too_late', { day: formatDay(props.max) })
        : '';
}

function typed(): void {
    const value = parseDay(text.value);
    const message = text.value.trim() === '' ? '' : wrong(value);

    // While somebody writes, only the form knows that it is not finished.
    input.value?.setCustomValidity(message);
    problem.value = '';
    pass(message === '' ? (value ?? '') : '');
}

/** Done with typing: take a short year, write the day out in full or say what is wrong. */
function settle(): void {
    if (text.value === written(day.value)) {
        return;
    }

    if (text.value.trim() === '') {
        tell('');

        return;
    }

    const value = parseDay(text.value, true);
    const message = wrong(value);
    tell(message);

    if (value !== null && message === '') {
        pass(value);
        text.value = written(value);
    }
}

/** Nobody hears of a change to a day that was not understood: a list or a plan would lose its date. */
function changed(event: Event): void {
    settle();

    if (problem.value) {
        event.stopPropagation();
    } else {
        emit('change', event);
    }
}

function left(event: FocusEvent): void {
    settle();

    // Emptied: a page with a usual day has put it in by now, and shows it.
    if (text.value.trim() === '') {
        text.value = written(day.value);
    }

    if (!open.value) {
        emit('blur', event);
    }
}

async function choose(value: string): Promise<void> {
    pass(value);
    text.value = written(value);
    tell('');
    open.value = false;
    await nextTick();
    input.value?.focus();
    // As after typing, for lists that filter on a change.
    input.value?.dispatchEvent(new Event('change', { bubbles: true }));
}

/** The first time the calendar arrives later and does this itself; after that a window behind would keep the focus. */
function focusDay(event: Event): void {
    (event.target as HTMLElement)
        .querySelector<HTMLElement>(
            '[data-reka-calendar-cell-trigger][tabindex="0"]',
        )
        ?.focus();
}

defineExpose({
    focus: () => input.value?.focus(),
    understood: () => input.value?.validity.valid !== false,
});
</script>

<template>
    <PopoverRoot v-model:open="open">
        <div
            :class="cn('w-full min-w-0', props.class)"
            @focusout="open && $event.stopPropagation()"
        >
            <PopoverAnchor as-child>
                <div class="relative">
                    <input
                        ref="input"
                        v-model="text"
                        :data-day="day"
                        :maxlength="40"
                        dir="auto"
                        data-slot="input"
                        class="h-9 w-full min-w-0 rounded-input border border-input bg-transparent py-1 ps-3 pe-10 text-base shadow-xs outline-hidden transition-[color,box-shadow] selection:bg-primary selection:text-primary-foreground placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50 aria-invalid:border-destructive aria-invalid:ring-destructive md:text-sm dark:bg-input/30 pointer-coarse:h-10"
                        autocomplete="off"
                        :placeholder="pattern"
                        :disabled="disabled"
                        v-bind="others"
                        :aria-invalid="problem ? true : others['aria-invalid']"
                        :aria-describedby="
                            problem ? hint : others['aria-describedby']
                        "
                        @input="typed"
                        @change="changed"
                        @keydown.enter.capture="settle"
                        @blur="left"
                    />
                    <PopoverTrigger
                        type="button"
                        :disabled="disabled"
                        :aria-label="$t('core:date.open')"
                        class="absolute inset-y-0 end-0 flex w-9 items-center justify-center rounded-input text-muted-foreground outline-hidden hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring disabled:opacity-50 pointer-coarse:w-10"
                        data-test="open-calendar"
                        @pointerdown.prevent
                    >
                        <CalendarDays class="size-4" aria-hidden="true" />
                    </PopoverTrigger>
                </div>
            </PopoverAnchor>
            <p
                v-if="problem"
                :id="hint"
                role="alert"
                class="mt-1 text-sm text-destructive"
            >
                {{ problem }}
            </p>
        </div>
        <PopoverPortal>
            <PopoverContent
                align="start"
                :side-offset="4"
                :collision-padding="8"
                :aria-label="$t('core:date.choose')"
                class="z-50 rounded-card border bg-popover p-3 text-popover-foreground shadow-md outline-hidden"
                data-test="calendar"
                @open-auto-focus.prevent="focusDay"
                @close-auto-focus.prevent
                @escape-key-down="input?.focus()"
            >
                <DateCalendar
                    :day="day"
                    :min="min"
                    :max="max"
                    @choose="choose"
                />
            </PopoverContent>
        </PopoverPortal>
    </PopoverRoot>
</template>
