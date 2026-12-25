<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
// The person's own day: open tasks, the next seven days and what is new for them.
import { Link } from '@inertiajs/vue3';
import { TriangleAlert } from '@lucide/vue';
import { computed, ref } from 'vue';
import NotificationController from '@/actions/App/Http/Controllers/NotificationController';
import ColorDot from '@/components/ColorDot.vue';
import { formatDateTime, formatDay, formatPlain } from '@/i18n/formats';
import { dayNumber, dayText, weekday } from '@/lib/gantt';

const props = defineProps<{
    tasks: {
        today: string;
        all: string;
        rows: {
            id: string;
            key: string;
            title: string;
            project: string;
            project_id: string;
            status: string;
            due: string | null;
            href: string;
        }[];
    } | null;
    news: { id: string; message: string; at: string; read: boolean }[];
}>();

const SHOWN = 8;
/** "" for all days. */
const day = ref('');

const week = computed(() => {
    const start = dayNumber(props.tasks?.today ?? '1970-01-01');

    return Array.from({ length: 7 }, (_, i) => {
        const date = dayText(start + i);

        return {
            date,
            weekday: weekday(start + i) + 1,
            number: Number(date.slice(8)),
            due: (props.tasks?.rows ?? []).filter((r) => r.due === date).length,
        };
    });
});

const rows = computed(() => {
    const all = props.tasks?.rows ?? [];

    return day.value === ''
        ? all.slice(0, SHOWN)
        : all.filter((r) => r.due === day.value);
});
</script>

<template>
    <div class="grid gap-4 lg:grid-cols-3">
        <section
            v-if="tasks"
            class="space-y-4 rounded-card border bg-card p-5 lg:col-span-2"
            data-test="my-tasks"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-lg font-semibold">
                    {{ $t('core:dashboard.my_tasks') }}
                </h2>
                <button
                    v-if="day !== ''"
                    type="button"
                    class="text-sm text-link underline-offset-4 hover:underline"
                    @click="day = ''"
                >
                    {{ $t('core:dashboard.all_days') }}
                </button>
            </div>
            <div
                class="grid grid-cols-7 gap-1"
                role="group"
                :aria-label="$t('core:dashboard.week')"
            >
                <button
                    v-for="(d, i) in week"
                    :key="d.date"
                    type="button"
                    class="flex flex-col items-center gap-0.5 rounded-input py-2 text-sm transition focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-card focus-visible:outline-hidden"
                    :class="
                        day === d.date
                            ? 'bg-primary text-primary-foreground'
                            : i === 0
                              ? 'bg-accent text-accent-foreground ring-1 ring-primary'
                              : 'bg-muted hover:bg-accent'
                    "
                    :aria-pressed="day === d.date"
                    :aria-current="i === 0 ? 'date' : undefined"
                    :aria-label="
                        $t('core:dashboard.day', {
                            day: `${$t(`work:calendar.weekday.${d.weekday}`)} ${formatDay(d.date)}`,
                            count: d.due,
                        })
                    "
                    @click="day = day === d.date ? '' : d.date"
                >
                    <span class="text-xs">{{
                        $t(`work:calendar.weekday.${d.weekday}`)
                    }}</span>
                    <span class="font-semibold tabular-nums">{{
                        formatPlain(d.number)
                    }}</span>
                    <span
                        class="size-1.5 rounded-full"
                        :class="
                            d.due === 0
                                ? ''
                                : day === d.date
                                  ? 'bg-primary-foreground'
                                  : 'bg-primary'
                        "
                        aria-hidden="true"
                    />
                </button>
            </div>
            <p v-if="rows.length === 0" class="text-sm text-muted-foreground">
                {{
                    $t(
                        day === ''
                            ? 'core:dashboard.no_tasks'
                            : 'core:dashboard.no_tasks_day',
                    )
                }}
            </p>
            <ul v-else class="divide-y">
                <li v-for="r in rows" :key="r.id">
                    <Link
                        :href="r.href"
                        class="flex items-center gap-3 rounded-input px-2 py-2 text-sm hover:bg-muted focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
                    >
                        <ColorDot :of="r.project_id" />
                        <span class="min-w-0 flex-1">
                            <span class="block truncate font-medium"
                                ><bdi>{{ r.title }}</bdi></span
                            >
                            <span class="block truncate text-muted-foreground"
                                ><bdi>{{ r.key }}</bdi> ·
                                <bdi>{{ r.project }}</bdi></span
                            >
                        </span>
                        <span
                            class="hidden shrink-0 rounded-full bg-muted px-2 py-0.5 text-xs sm:inline dark:bg-accent"
                            ><bdi>{{ r.status }}</bdi></span
                        >
                        <template v-if="r.due && r.due < tasks.today">
                            <TriangleAlert
                                class="size-4 shrink-0 text-destructive"
                                aria-hidden="true"
                            />
                            <span class="sr-only">{{
                                $t('core:dashboard.late')
                            }}</span>
                        </template>
                        <bdi
                            v-if="r.due"
                            class="shrink-0 tabular-nums"
                            :class="
                                r.due < tasks.today
                                    ? 'font-medium text-destructive'
                                    : 'text-muted-foreground'
                            "
                            >{{ formatDay(r.due) }}</bdi
                        >
                    </Link>
                </li>
            </ul>
            <Link
                :href="tasks.all"
                class="inline-block text-sm text-link underline-offset-4 hover:underline pointer-coarse:py-1"
                >{{ $t('core:dashboard.all_tasks') }}</Link
            >
        </section>

        <section class="space-y-3 rounded-card border bg-card p-5">
            <h2 class="text-lg font-semibold">
                {{ $t('core:dashboard.news') }}
            </h2>
            <p v-if="news.length === 0" class="text-sm text-muted-foreground">
                {{ $t('core:dashboard.no_news') }}
            </p>
            <ul v-else class="divide-y">
                <li v-for="n in news" :key="n.id">
                    <Link
                        :href="NotificationController.open(n.id)"
                        as="button"
                        class="w-full rounded-input px-2 py-2 text-start text-sm hover:bg-muted focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
                    >
                        <span class="flex items-start gap-2">
                            <span
                                class="mt-1.5 size-2 shrink-0 rounded-full"
                                :class="n.read ? '' : 'bg-primary'"
                                aria-hidden="true"
                            />
                            <span
                                class="min-w-0 break-words"
                                :class="n.read ? '' : 'font-medium'"
                                ><span v-if="!n.read" class="sr-only">{{
                                    $t('core:dashboard.unread')
                                }}</span>
                                <bdi>{{ n.message }}</bdi></span
                            >
                        </span>
                        <bdi class="block text-xs text-muted-foreground">{{
                            formatDateTime(n.at)
                        }}</bdi>
                    </Link>
                </li>
            </ul>
        </section>
    </div>
</template>
