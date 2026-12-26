<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import TimesheetTabs from '../components/TimesheetTabs.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import { computed } from 'vue';
import TimesheetController from '@/actions/Modules/Timesheets/Http/TimesheetController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { formatDay, formatMonth, formatPlain } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { dayNumber, weekday } from '@/lib/gantt';
import { formatHours } from '@/lib/hours';
import OfflineTime from '../components/OfflineTime.vue';

/** PRD-TIME-03: the own time of a month, day by day. */
type Day = {
    date: string;
    minutes: number;
    off: { label: string; away: boolean } | null;
    entries: { name: string; minutes: number; status: string }[];
};

const props = defineProps<{
    month: string;
    today: string;
    days: Day[];
    total: number;
    /** What waits to be handed in; null for whoever books no time. */
    submit: {
        locked: boolean;
        minutes: number;
        days: number;
        missing: string[];
    } | null;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('timesheets:title'), href: TimesheetController.index() },
            {
                title: t('timesheets:calendar.title'),
                href: TimesheetController.calendar(),
            },
        ],
    }),
});

const form = useForm({});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

function submitMonth(): void {
    form.transform(() => ({ month: props.month })).post(
        TimesheetController.submit.url(),
        { preserveScroll: true },
    );
}

const SHOWN = 3;
const weeks = computed(() =>
    Array.from({ length: Math.ceil(props.days.length / 7) }, (_, i) =>
        props.days.slice(i * 7, i * 7 + 7),
    ),
);
/** 1 is Monday; the week starts on the day of the settings. */
const weekdays = computed(() =>
    props.days.slice(0, 7).map((d) => weekday(dayNumber(d.date)) + 1),
);
const sum = (week: Day[]) => week.reduce((all, d) => all + d.minutes, 0);
const inside = (d: Day) => d.date.startsWith(props.month);

function other(by: number): string {
    const [year, month] = props.month.split('-').map(Number);

    return new Date(Date.UTC(year ?? 2026, (month ?? 1) - 1 + by, 1))
        .toISOString()
        .slice(0, 7);
}
</script>

<template>
    <Head :title="$t('timesheets:calendar.title')" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="$t('timesheets:calendar.title')"
                :description="$t('timesheets:calendar.description')"
            />
        </div>
        <TimesheetTabs current="calendar" />
        <div class="flex flex-wrap items-center gap-2">
            <Button as-child size="icon" variant="outline"
                ><Link
                    :href="
                        TimesheetController.calendar({
                            query: { month: other(-1) },
                        })
                    "
                    :aria-label="$t('timesheets:calendar.before')"
                    data-test="month-before"
                    ><ChevronLeft aria-hidden="true" /></Link
            ></Button>
            <h2 class="min-w-24 text-center font-medium">
                <bdi>{{ formatMonth(month) }}</bdi>
            </h2>
            <Button as-child size="icon" variant="outline"
                ><Link
                    :href="
                        TimesheetController.calendar({
                            query: { month: other(1) },
                        })
                    "
                    :aria-label="$t('timesheets:calendar.after')"
                    data-test="month-after"
                    ><ChevronRight aria-hidden="true" /></Link
            ></Button>
        </div>

        <OfflineTime />

        <p data-test="month-total">
            {{ $t('timesheets:calendar.total') }}:
            <strong
                ><bdi>{{ formatHours(total) }}</bdi></strong
            >
        </p>

        <div v-if="submit" class="space-y-2" data-test="submit-box">
            <p v-if="submit.locked" class="text-sm text-muted-foreground">
                {{ $t('timesheets:month.locked') }}
            </p>
            <template v-else-if="submit.days > 0">
                <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                    <Button
                        :disabled="form.processing"
                        data-test="submit-month"
                        @click="submitMonth"
                        >{{ $t('timesheets:submit_month') }}</Button
                    >
                    <p class="text-sm" data-test="submit-ready">
                        {{
                            $t('timesheets:month.ready', {
                                hours: formatHours(submit.minutes),
                                days: submit.days,
                            })
                        }}
                    </p>
                </div>
                <InputError
                    :message="errors.description ?? errors.date ?? errors.month"
                />
            </template>
            <p v-else class="text-sm text-muted-foreground">
                {{ $t('timesheets:month.done') }}
            </p>
            <p
                v-if="!submit.locked && submit.missing.length > 0"
                class="text-sm text-muted-foreground"
                data-test="submit-missing"
            >
                {{
                    $t('timesheets:month.missing', {
                        days: submit.missing
                            .map((d) => formatDay(d))
                            .join(', '),
                    })
                }}
            </p>
        </div>

        <div class="relative overflow-x-auto rounded-lg border">
            <table class="w-full min-w-[40rem] table-fixed text-sm">
                <thead>
                    <tr class="border-b text-muted-foreground">
                        <th
                            v-for="n in weekdays"
                            :key="n"
                            scope="col"
                            class="p-2 text-start font-medium"
                        >
                            {{ $t(`timesheets:calendar.weekday.${n}`) }}
                        </th>
                        <th scope="col" class="w-20 p-2 text-end font-medium">
                            {{ $t('timesheets:calendar.week') }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="week in weeks"
                        :key="week[0].date"
                        class="border-b last:border-0"
                    >
                        <td
                            v-for="d in week"
                            :key="d.date"
                            class="h-28 border-e p-1 align-top"
                            :class="inside(d) ? '' : 'bg-muted/50'"
                            :data-test="`day-${d.date}`"
                        >
                            <Link
                                :href="
                                    TimesheetController.day({
                                        query: { date: d.date },
                                    })
                                "
                                class="block h-full rounded p-1 hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
                                :aria-current="
                                    d.date === today ? 'date' : undefined
                                "
                            >
                                <span
                                    class="flex items-baseline justify-between gap-1"
                                >
                                    <time
                                        :datetime="d.date"
                                        :title="formatDay(d.date)"
                                        class="rounded px-1 text-xs"
                                        :class="
                                            d.date === today
                                                ? 'bg-primary text-primary-foreground'
                                                : 'text-muted-foreground'
                                        "
                                        >{{
                                            formatPlain(Number(d.date.slice(8)))
                                        }}</time
                                    >
                                    <strong v-if="d.minutes > 0"
                                        ><bdi>{{
                                            formatHours(d.minutes)
                                        }}</bdi></strong
                                    >
                                </span>
                                <span
                                    v-if="d.off"
                                    class="mt-1 block truncate text-xs text-muted-foreground"
                                    :title="d.off.label"
                                    ><bdi>{{ d.off.label }}</bdi></span
                                >
                                <span
                                    v-for="(e, i) in d.entries.slice(0, SHOWN)"
                                    :key="i"
                                    class="mt-1 block truncate rounded border-s-4 bg-accent px-1.5 py-0.5 text-xs"
                                    :class="
                                        e.status === 'approved'
                                            ? 'border-success-solid'
                                            : e.status === 'rejected'
                                              ? 'border-danger'
                                              : 'border-primary'
                                    "
                                    :title="`${e.name} ${formatHours(e.minutes)}, ${t(`timesheets:status.${e.status}`)}`"
                                    ><bdi class="me-1">{{
                                        formatHours(e.minutes)
                                    }}</bdi>
                                    <bdi>{{ e.name }}</bdi></span
                                >
                                <span
                                    v-if="d.entries.length > SHOWN"
                                    class="mt-1 block text-xs text-muted-foreground"
                                    >{{
                                        $t('timesheets:calendar.more', {
                                            count: d.entries.length - SHOWN,
                                        })
                                    }}</span
                                >
                            </Link>
                        </td>
                        <td class="p-2 text-end align-top font-medium">
                            <bdi>{{ formatHours(sum(week)) }}</bdi>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
