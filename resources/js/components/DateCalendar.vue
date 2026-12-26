<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import type { DateValue } from '@internationalized/date';
import {
    createCalendar,
    GregorianCalendar,
    parseDate,
    toCalendar,
    today,
} from '@internationalized/date';
import {
    ChevronLeft,
    ChevronRight,
    ChevronsLeft,
    ChevronsRight,
} from '@lucide/vue';
import {
    CalendarCell,
    CalendarCellTrigger,
    CalendarGrid,
    CalendarGridBody,
    CalendarGridHead,
    CalendarGridRow,
    CalendarHeadCell,
    CalendarHeader,
    CalendarHeading,
    CalendarNext,
    CalendarPrev,
    CalendarRoot,
} from 'reka-ui';
import { Button } from '@/components/ui/button';
import { calendarLocale, calendarOf } from '@/i18n/dates';
import { formatDay, formatsLocale, formatsMeta } from '@/i18n/formats';

/** The month of a date field (S-1807): arrow keys, page keys and touch come with the calendar. */
const props = defineProps<{ day: string; min?: string; max?: string }>();
const emit = defineEmits<{ choose: [day: string] }>();

const calendar = createCalendar(calendarOf(formatsMeta()));
const here = (day: string | undefined): DateValue | undefined =>
    day ? toCalendar(parseDate(day), calendar) : undefined;
const now = today(formatsMeta().timeZone).toString();
const value = here(props.day);

function choose(day: DateValue | DateValue[] | undefined): void {
    if (day && !Array.isArray(day)) {
        emit('choose', toCalendar(day, new GregorianCalendar()).toString());
    }
}

// Persian and Arabic have no short names of the days: whole words would run into each other.
const short = /^(fa|ar)/.test(formatsLocale()) ? 'narrow' : 'short';
const allowed =
    (!props.min || now >= props.min) && (!props.max || now <= props.max);
const step =
    'inline-flex size-9 items-center justify-center rounded-input outline-hidden hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring disabled:opacity-50 pointer-coarse:size-10';
</script>

<template>
    <CalendarRoot
        v-slot="{ weekDays, grid }"
        :model-value="value"
        :default-placeholder="value ?? here(now)"
        :min-value="here(min)"
        :max-value="here(max)"
        :locale="calendarLocale(formatsLocale())"
        :week-starts-on="calendar.identifier === 'gregory' ? 1 : undefined"
        :weekday-format="short"
        :calendar-label="$t('core:date.choose')"
        initial-focus
        prevent-deselect
        fixed-weeks
        @update:model-value="choose"
    >
        <CalendarHeader class="flex items-center gap-1">
            <CalendarPrev
                :class="step"
                :prev-page="(at: DateValue) => at.subtract({ years: 1 })"
                :aria-label="$t('core:date.year_before')"
                ><ChevronsLeft class="size-4"
            /></CalendarPrev>
            <CalendarPrev
                :class="step"
                :aria-label="$t('core:date.month_before')"
                ><ChevronLeft class="size-4"
            /></CalendarPrev>
            <CalendarHeading class="flex-1 text-center text-sm font-medium" />
            <CalendarNext
                :class="step"
                :aria-label="$t('core:date.month_after')"
                ><ChevronRight class="size-4"
            /></CalendarNext>
            <CalendarNext
                :class="step"
                :next-page="(at: DateValue) => at.add({ years: 1 })"
                :aria-label="$t('core:date.year_after')"
                ><ChevronsRight class="size-4"
            /></CalendarNext>
        </CalendarHeader>
        <CalendarGrid
            v-for="month in grid"
            :key="month.value.toString()"
            class="mt-2 w-full border-collapse"
        >
            <CalendarGridHead>
                <CalendarGridRow>
                    <CalendarHeadCell
                        v-for="(name, i) in weekDays"
                        :key="i"
                        class="h-8 text-xs font-normal text-muted-foreground"
                        >{{ name }}</CalendarHeadCell
                    >
                </CalendarGridRow>
            </CalendarGridHead>
            <CalendarGridBody>
                <CalendarGridRow
                    v-for="(week, i) in month.rows"
                    :key="`week-${i}`"
                >
                    <CalendarCell
                        v-for="date in week"
                        :key="date.toString()"
                        :date="date"
                        class="p-0 text-center"
                    >
                        <CalendarCellTrigger
                            :day="date"
                            :month="month.value"
                            class="inline-flex size-9 cursor-pointer items-center justify-center rounded-input text-sm outline-hidden hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring data-disabled:pointer-events-none data-disabled:opacity-40 data-outside-view:text-muted-foreground data-selected:bg-primary data-selected:text-primary-foreground data-today:font-semibold data-today:underline pointer-coarse:size-10"
                        />
                    </CalendarCell>
                </CalendarGridRow>
            </CalendarGridBody>
        </CalendarGrid>
        <Button
            type="button"
            variant="outline"
            size="sm"
            class="mt-2 w-full"
            :disabled="!allowed"
            data-test="today"
            @click="emit('choose', now)"
            >{{ $t('core:date.today', { day: formatDay(now) }) }}</Button
        >
    </CalendarRoot>
</template>
