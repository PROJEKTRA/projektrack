<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import WorkingTimeController from '@/actions/Modules/Absences/Http/WorkingTimeController';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatHours, parseHours } from '@/lib/hours';
import { requestJson } from '@/lib/requestJson';
import AbsenceTabs from '../components/AbsenceTabs.vue';
import YearSwitch from '../components/YearSwitch.vue';
import { amountText, hoursText } from '../halves';
import { week } from '../week';

const props = defineProps<{
    year: number;
    person: { id: string; name: string };
    people: { value: string; text: string }[];
    /** Only for who manages absences (S-1855). */
    departments?: { id: string; name: string }[];
    /** The people of the department that is chosen, side by side. */
    department?: {
        id: string;
        people: {
            id: string;
            name: string;
            active: boolean;
            /** The last day of somebody who left. */
            until: string | null;
            /** From when hours to work are counted. */
            since: string | null;
            before: number;
            target: number;
            worked: number;
            absent: number;
            adjusted: number;
            balance: number;
        }[];
        page: number;
        pages: number;
    } | null;
    /** Minutes carried from the years before. */
    before: number;
    balance: number;
    /** Who left: the last day hours to work are counted for. */
    until: string | null;
    months: {
        month: string;
        target: number;
        worked: number;
        absent: number;
        adjusted: number;
        balance: number;
    }[];
    times: { valid_from: string; minutes: number[] }[];
    /** The usual week of the company, as far as it counts for the person. */
    usual: { valid_from: string; minutes: number[] }[];
    adjustments: {
        id: string;
        day: string;
        minutes: number;
        reason: string;
    }[];
    today: string;
    canManage: boolean;
    tabs: {
        request: boolean;
        approve: boolean;
        manage: boolean;
        time: boolean;
    };
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('absences:time.title'),
                href: WorkingTimeController.index(),
            },
        ],
    }),
});

const columns = ['target', 'worked', 'absent', 'adjusted', 'balance'] as const;
// Overtime of the years before is part of the balance.
const ofPeople = ['before', ...columns] as const;
const page = (query: {
    year?: number;
    person?: string;
    department?: string | null;
    page?: number;
}) =>
    WorkingTimeController.index.url({
        query: {
            year: query.year ?? props.year,
            person: props.canManage
                ? (query.person ?? props.person.id)
                : undefined,
            department_id:
                (query.department === undefined
                    ? props.department?.id
                    : query.department) ?? undefined,
            page: query.page,
        },
    });

const errorsOf = (f: { errors: unknown }) =>
    f.errors as Record<string, string | undefined>;

const open = ref(false);
const form = useForm({ valid_from: '', days: [] as string[] });
const local = ref('');

function edit(): void {
    const minutes = (props.times.at(-1) ?? props.usual.at(-1))?.minutes ?? [
        480, 480, 480, 480, 480, 0, 0,
    ];
    form.clearErrors();
    local.value = '';
    form.valid_from =
        props.times.length || props.usual.length
            ? props.today
            : `${props.today.slice(0, 7)}-01`;
    form.days = minutes.map(formatHours);
    open.value = true;
}

/** The minutes of the days as typed; null where it is no time. */
const typed = (): (number | null)[] =>
    form.days.map((d) => {
        const minutes = d.trim() === '' ? 0 : parseHours(d);

        return minutes === null || minutes > 1440 ? null : minutes;
    });

type Left = { days: number; minutes: number; day_minutes: number };
/** What the change would do to the vacation (S-1854). */
const vacation = ref<{
    year: number;
    before: Left;
    after: Left;
    recounted: number;
} | null>(null);
let timer: ReturnType<typeof setTimeout> | undefined;
let asked = 0;
watch(
    () => [open.value, form.valid_from, ...form.days],
    () => {
        clearTimeout(timer);
        const mine = ++asked;
        vacation.value = null;
        const minutes = typed();

        if (!open.value || !form.valid_from || minutes.includes(null)) {
            return;
        }

        timer = setTimeout(async () => {
            const answer = await requestJson<
                NonNullable<typeof vacation.value>
            >('POST', WorkingTimeController.preview.url(props.person.id), {
                valid_from: form.valid_from,
                minutes,
            });

            // An answer to what was typed before is no longer true.
            if (mine === asked && answer.ok) {
                vacation.value = answer.data;
            }
        }, 400);
    },
);
onBeforeUnmount(() => clearTimeout(timer));

function save(): void {
    const minutes = typed();

    if (minutes.includes(null)) {
        local.value = t('absences:time.invalid');

        return;
    }

    local.value = '';
    form.transform((d) => ({ valid_from: d.valid_from, minutes })).put(
        WorkingTimeController.update.url(props.person.id),
        { preserveScroll: true, onSuccess: () => (open.value = false) },
    );
}

const adjustOpen = ref(false);
const adjust = useForm({
    day: props.today,
    hours: '',
    direction: 'add',
    reason: '',
});
const adjustErrors = computed(() => ({
    ...errorsOf(adjust),
    hours: errorsOf(adjust).minutes,
}));

function saveAdjustment(): void {
    adjust
        .transform((d) => {
            const minutes = parseHours(d.hours);

            return {
                day: d.day,
                reason: d.reason,
                minutes:
                    minutes === null
                        ? null
                        : d.direction === 'take'
                          ? -minutes
                          : minutes,
            };
        })
        .post(WorkingTimeController.adjust.url(props.person.id), {
            preserveScroll: true,
            onSuccess: () => {
                adjustOpen.value = false;
                adjust.reset();
            },
        });
}
</script>

<template>
    <Head :title="$t('absences:time.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="`${$t('absences:time.title')} ${year}`"
            :description="$t('absences:time.description')"
        />
        <AbsenceTabs :tabs="tabs" current="time" />
        <div class="flex flex-wrap items-end gap-2">
            <YearSwitch :year="year" :href="(y) => page({ year: y })" />
            <SelectField
                v-if="canManage"
                :model-value="person.id"
                name="person"
                :label="$t('absences:field.person')"
                :errors="{}"
                :options="people"
                @update:model-value="
                    (id: string) =>
                        router.get(page({ person: id, department: null }))
                "
            />
            <SelectField
                v-if="departments && departments.length > 0"
                :model-value="department?.id ?? 'none'"
                name="department_id"
                :label="$t('core:departments.one')"
                :errors="{}"
                :options="[
                    { value: 'none', text: $t('absences:time.one_person') },
                    ...departments.map((d) => ({ value: d.id, text: d.name })),
                ]"
                @update:model-value="
                    (id: string) =>
                        router.get(
                            page({ department: id === 'none' ? null : id }),
                        )
                "
            />
        </div>

        <section
            v-if="department"
            class="space-y-2"
            data-test="department-hours"
        >
            <div class="relative overflow-x-auto rounded-lg border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th
                                scope="col"
                                class="px-3 py-2 text-start font-medium"
                            >
                                {{ $t('absences:field.person') }}
                            </th>
                            <th
                                v-for="c in ofPeople"
                                :key="c"
                                scope="col"
                                class="px-3 py-2 text-end font-medium"
                            >
                                {{ $t(`absences:time.${c}`) }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="p in department.people"
                            :key="p.id"
                            class="border-t"
                        >
                            <th
                                scope="row"
                                class="px-3 py-2 text-start font-normal"
                            >
                                <Link
                                    :href="
                                        page({ person: p.id, department: null })
                                    "
                                    class="underline underline-offset-4"
                                    ><bdi>{{ p.name }}</bdi></Link
                                >
                                <span
                                    v-if="!p.active"
                                    class="ms-1 text-muted-foreground"
                                    >({{ $t('core:users.inactive')
                                    }}<template v-if="p.until"
                                        >,
                                        <bdi>{{
                                            formatDay(p.until)
                                        }}</bdi></template
                                    >)</span
                                >
                                <span
                                    v-if="!p.since || p.since > `${year}-01-01`"
                                    class="block text-xs text-muted-foreground"
                                    >{{
                                        p.since
                                            ? $t('absences:time.since', {
                                                  date: formatDay(p.since),
                                              })
                                            : $t('absences:time.none')
                                    }}</span
                                >
                            </th>
                            <td
                                v-for="c in ofPeople"
                                :key="c"
                                class="px-3 py-2 text-end tabular-nums"
                                :class="
                                    c === 'balance' && p[c] < 0
                                        ? 'text-destructive'
                                        : ''
                                "
                            >
                                <bdi>{{ formatHours(p[c]) }}</bdi>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p class="text-sm text-muted-foreground">
                {{ $t('absences:time.people_today') }}
            </p>
            <nav
                v-if="department.pages > 1"
                class="flex gap-2"
                :aria-label="$t('core:departments.one')"
            >
                <Button
                    v-if="department.page > 1"
                    as-child
                    variant="outline"
                    size="sm"
                    ><Link :href="page({ page: department.page - 1 })">{{
                        $t('core:audit.page.previous')
                    }}</Link></Button
                >
                <Button
                    v-if="department.page < department.pages"
                    as-child
                    variant="outline"
                    size="sm"
                    ><Link :href="page({ page: department.page + 1 })">{{
                        $t('core:audit.page.next')
                    }}</Link></Button
                >
            </nav>
        </section>
        <template v-else>
            <p class="text-lg font-medium" data-test="overtime">
                {{ $t('absences:time.balance') }}:
                <bdi :class="balance < 0 ? 'text-destructive' : ''">{{
                    formatHours(balance)
                }}</bdi>
            </p>
            <p
                v-if="until"
                class="text-sm text-muted-foreground"
                data-test="until"
            >
                {{ $t('absences:time.until', { date: formatDay(until) }) }}
            </p>

            <section class="space-y-2">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="font-medium">{{ $t('absences:time.model') }}</h2>
                    <Button
                        v-if="canManage"
                        size="sm"
                        variant="secondary"
                        data-test="set-working-time"
                        @click="edit"
                        >{{ $t('absences:time.set') }}</Button
                    >
                </div>
                <ul v-if="usual.length > 0" class="text-sm" data-test="usual">
                    <li v-for="m in usual" :key="m.valid_from">
                        {{ $t('absences:time.from') }}
                        <bdi>{{ formatDay(m.valid_from) }}</bdi>:
                        <bdi>{{ week(m.minutes) }}</bdi> ({{
                            $t('absences:usual.week')
                        }})
                    </li>
                </ul>
                <p
                    v-else-if="times.length === 0"
                    class="text-sm text-muted-foreground"
                >
                    {{ $t('absences:time.empty') }}
                </p>
                <ul v-if="times.length > 0" class="text-sm">
                    <li v-for="m in times" :key="m.valid_from">
                        {{ $t('absences:time.from') }}
                        <bdi>{{ formatDay(m.valid_from) }}</bdi>:
                        <bdi>{{ week(m.minutes) }}</bdi>
                    </li>
                </ul>
            </section>

            <div
                v-if="months.length > 0"
                class="relative overflow-x-auto rounded-lg border"
            >
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th
                                scope="col"
                                class="px-3 py-2 text-start font-medium"
                            >
                                {{ $t('absences:time.month') }}
                            </th>
                            <th
                                v-for="c in columns"
                                :key="c"
                                scope="col"
                                class="px-3 py-2 text-end font-medium"
                            >
                                {{ $t(`absences:time.${c}`) }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="before !== 0" class="border-t">
                            <th
                                scope="row"
                                colspan="5"
                                class="px-3 py-2 text-start font-normal"
                            >
                                {{ $t('absences:time.before') }}
                            </th>
                            <td class="px-3 py-2 text-end tabular-nums">
                                <bdi>{{ formatHours(before) }}</bdi>
                            </td>
                        </tr>
                        <tr v-for="m in months" :key="m.month" class="border-t">
                            <th
                                scope="row"
                                class="px-3 py-2 text-start font-normal"
                            >
                                <bdi>{{ m.month }}</bdi>
                            </th>
                            <td
                                v-for="c in columns"
                                :key="c"
                                class="px-3 py-2 text-end tabular-nums"
                            >
                                <bdi>{{ formatHours(m[c]) }}</bdi>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <section class="space-y-2">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="font-medium">
                        {{ $t('absences:time.adjustments') }}
                    </h2>
                    <Button
                        v-if="canManage"
                        size="sm"
                        variant="secondary"
                        data-test="adjust-overtime"
                        @click="adjustOpen = true"
                        >{{ $t('absences:time.adjust') }}</Button
                    >
                </div>
                <p
                    v-if="adjustments.length === 0"
                    class="text-sm text-muted-foreground"
                >
                    {{ $t('absences:time.no_adjustments') }}
                </p>
                <ul v-else class="divide-y rounded-lg border text-sm">
                    <li v-for="a in adjustments" :key="a.id" class="px-3 py-2">
                        <bdi>{{ formatDay(a.day) }}</bdi>:
                        <bdi>{{ formatHours(a.minutes) }}</bdi>,
                        <bdi>{{ a.reason }}</bdi>
                    </li>
                </ul>
            </section>
        </template>
    </div>

    <FormDialog
        v-model:open="open"
        :title="`${$t('absences:time.set')}: ${person.name}`"
        :description="$t('absences:time.set_hint')"
        :save="$t('absences:save')"
        :processing="form.processing"
        @submit="save"
    >
        <TextField
            v-model="form.valid_from"
            class="sm:col-span-2"
            name="valid_from"
            type="date"
            :label="$t('absences:time.from')"
            :hint="$t('absences:hint.time_from')"
            :errors="errorsOf(form)"
            required
        />
        <TextField
            v-for="(_, i) in form.days"
            :key="i"
            v-model="form.days[i]"
            :name="`day_${i + 1}`"
            :label="$t(`absences:time.day.${i + 1}`)"
            :errors="{}"
        />
        <InputError
            class="sm:col-span-2"
            :message="local || errorsOf(form).minutes"
        />
        <div
            v-if="vacation"
            class="space-y-1 text-sm sm:col-span-2"
            role="status"
            data-test="vacation-after"
        >
            <p>
                {{
                    $t('absences:time.vacation', {
                        year: String(vacation.year),
                        before: amountText(
                            vacation.before.days,
                            vacation.before.minutes,
                        ),
                        before_day: hoursText(vacation.before.day_minutes),
                        after: amountText(
                            vacation.after.days,
                            vacation.after.minutes,
                        ),
                        after_day: hoursText(vacation.after.day_minutes),
                    })
                }}
            </p>
            <p v-if="vacation.recounted > 0">
                {{
                    $t('absences:time.recounted', {
                        count: vacation.recounted,
                    })
                }}
            </p>
            <p class="text-muted-foreground">
                {{ $t('absences:time.vacation_hint') }}
            </p>
        </div>
    </FormDialog>
    <FormDialog
        v-model:open="adjustOpen"
        :title="`${$t('absences:time.adjust')}: ${person.name}`"
        :description="$t('absences:time.adjust_hint')"
        :save="$t('absences:save')"
        :processing="adjust.processing"
        @submit="saveAdjustment"
    >
        <TextField
            v-model="adjust.day"
            name="day"
            type="date"
            :label="$t('absences:field.day')"
            :errors="adjustErrors"
            required
        />
        <SelectField
            v-model="adjust.direction"
            name="direction"
            :label="$t('absences:time.direction')"
            :errors="{}"
            :options="[
                { value: 'add', text: $t('absences:time.add') },
                { value: 'take', text: $t('absences:time.take') },
            ]"
        />
        <TextField
            v-model="adjust.hours"
            name="hours"
            :label="$t('absences:time.hours')"
            :errors="adjustErrors"
            required
        />
        <TextField
            v-model="adjust.reason"
            name="reason"
            :maxlength="500"
            :label="$t('absences:time.reason')"
            :errors="adjustErrors"
            required
        />
    </FormDialog>
</template>
