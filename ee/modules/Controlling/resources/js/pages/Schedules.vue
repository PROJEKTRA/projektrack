<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ReportController from '@/actions/Modules/Controlling/Http/ReportController';
import ScheduleController from '@/actions/Modules/Controlling/Http/ScheduleController';
import EmptyState from '@/components/EmptyState.vue';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import PeoplePicker from '../components/PeoplePicker.vue';
import type { Targets } from '../lib/cards';

/** Reports sent by mail at fixed times (S-1924): each person gets an own one. */
type Schedule = {
    id: string;
    report: string;
    only_for: string | null;
    period: string;
    file_format: string;
    every: string;
    weekday: number | null;
    monthday: number | null;
    at_time: string;
    send_empty: boolean;
    people: string[];
    next_at: string | null;
    left_out: number;
    last: {
        due_at: string;
        sent: number;
        in_app: number;
        failed: number;
    } | null;
};

const props = defineProps<{
    schedules: Schedule[];
    left: { id: string; report: string; owner: string }[];
    reports: { key: string; name: string; of: string[] }[];
    targets: Targets;
    periods: string[];
    attached: string[];
    people: { id: string; name: string }[];
    me: string;
    mayChange: boolean;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('controlling:reports.title'),
                href: ReportController.index(),
            },
            {
                title: t('controlling:schedule.title'),
                href: ScheduleController.index(),
            },
        ],
    }),
});

const times = Array.from(
    { length: 48 },
    (_, i) =>
        `${String(Math.floor(i / 2)).padStart(2, '0')}:${i % 2 ? '30' : '00'}`,
);

const open = ref(false);
const changing = ref<string | null>(null);
const removing = ref<string | null>(null);
const form = useForm({
    report: '',
    only_for: '',
    period: 'last_week',
    file_format: 'xlsx',
    every: 'week',
    weekday: '1',
    monthday: '1',
    at_time: '07:00',
    send_empty: true,
    people: [] as string[],
});

const targets = computed(() =>
    (props.reports.find((r) => r.key === form.report)?.of ?? []).flatMap(
        (kind) =>
            props.targets[kind as keyof Targets].map((one) => ({
                value: `${kind}:${one.id}`,
                text: t(`controlling:cards.of_${kind}`, { name: one.name }),
            })),
    ),
);
watch(targets, (list) => {
    if (!list.some((one) => one.value === form.only_for)) {
        form.only_for = '';
    }
});

function edit(one: Schedule | null): void {
    changing.value = one?.id ?? null;
    form.clearErrors();
    form.report = one?.report ?? props.reports[0]?.key ?? '';
    form.only_for = one?.only_for ?? '';
    form.period = one?.period ?? 'last_week';
    form.file_format = one?.file_format ?? 'xlsx';
    form.every = one?.every ?? 'week';
    form.weekday = String(one?.weekday ?? 1);
    form.monthday = String(one?.monthday ?? 1);
    form.at_time = one?.at_time ?? '07:00';
    form.send_empty = one?.send_empty ?? true;
    form.people = [...(one?.people ?? [props.me])];
    open.value = true;
}

function save(): void {
    form.submit(
        changing.value
            ? ScheduleController.update(changing.value)
            : ScheduleController.store(),
        { preserveScroll: true, onSuccess: () => (open.value = false) },
    );
}

function remove(): void {
    if (removing.value) {
        router.delete(ScheduleController.destroy.url(removing.value), {
            preserveScroll: true,
        });
    }

    removing.value = null;
}

const name = (key: string) => t(`controlling:reports.${key}`);

/** "Every week, Monday, 07:00": when it goes out, in the time of the company. */
const when = (one: Schedule) =>
    [
        t(`controlling:schedule.every.${one.every}`),
        one.every === 'week'
            ? t(`controlling:schedule.weekday.${one.weekday}`)
            : one.every === 'month'
              ? `${one.monthday}.`
              : null,
        one.at_time,
    ]
        .filter(Boolean)
        .join(', ');
</script>

<template>
    <Head :title="$t('controlling:schedule.title')" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <Heading
                class="max-w-3xl"
                :title="$t('controlling:schedule.title')"
                :description="$t('controlling:schedule.help')"
            />
            <Button
                v-if="mayChange && reports.length"
                type="button"
                data-test="new"
                @click="edit(null)"
                >{{ $t('controlling:schedule.new') }}</Button
            >
        </div>

        <EmptyState
            v-if="schedules.length === 0"
            :title="$t('controlling:schedule.none')"
        />
        <ul v-else class="space-y-3">
            <li
                v-for="one in schedules"
                :key="one.id"
                class="flex flex-wrap items-start gap-3 rounded-card border bg-card p-4"
                data-test="schedule"
            >
                <div class="me-auto max-w-3xl space-y-1 text-sm">
                    <h2 class="text-base font-medium">
                        {{ name(one.report) }}
                    </h2>
                    <p>
                        <bdi>{{ when(one) }}</bdi>,
                        {{ $t(`controlling:cards.period.${one.period}`) }}
                    </p>
                    <p>
                        {{
                            $t('controlling:schedule.to_count', {
                                count: one.people.length,
                            })
                        }}
                    </p>
                    <p v-if="one.left_out" data-test="without-now">
                        {{
                            $t('controlling:schedule.left_out', {
                                count: one.left_out,
                            })
                        }}
                    </p>
                    <p class="text-muted-foreground">
                        {{
                            one.next_at
                                ? $t('controlling:schedule.next', {
                                      at: formatDateTime(one.next_at),
                                  })
                                : $t('controlling:schedule.still')
                        }}
                    </p>
                    <p v-if="one.last" class="text-muted-foreground">
                        {{
                            $t('controlling:schedule.last', {
                                at: formatDateTime(one.last.due_at),
                                sent: one.last.sent,
                                failed: one.last.failed,
                            })
                        }}
                        <template v-if="one.last.in_app">{{
                            $t('controlling:schedule.last_in_app', {
                                count: one.last.in_app,
                            })
                        }}</template>
                    </p>
                </div>
                <Button
                    v-if="mayChange"
                    type="button"
                    variant="outline"
                    data-test="edit"
                    @click="edit(one)"
                    >{{ $t('controlling:schedule.edit') }}</Button
                >
                <Button
                    type="button"
                    variant="ghost"
                    data-test="remove"
                    @click="removing = one.id"
                    >{{ $t('controlling:schedule.remove') }}</Button
                >
            </li>
        </ul>

        <section v-if="left.length" class="space-y-3" data-test="left">
            <Heading
                variant="small"
                :title="$t('controlling:share.left')"
                :description="$t('controlling:schedule.left_help')"
            />
            <ul class="space-y-3">
                <li
                    v-for="one in left"
                    :key="one.id"
                    class="flex flex-wrap items-center gap-3 rounded-card border bg-card p-4"
                >
                    <p class="me-auto text-sm">
                        {{ name(one.report) }}, <bdi>{{ one.owner }}</bdi>
                    </p>
                    <Button
                        type="button"
                        variant="outline"
                        data-test="take-over"
                        @click="
                            router.post(ScheduleController.takeOver.url(one.id))
                        "
                        >{{ $t('controlling:share.take_over') }}</Button
                    >
                    <Button
                        type="button"
                        variant="ghost"
                        @click="removing = one.id"
                        >{{ $t('controlling:schedule.remove') }}</Button
                    >
                </li>
            </ul>
        </section>

        <FormDialog
            v-model:open="open"
            :title="
                $t(
                    changing
                        ? 'controlling:schedule.edit'
                        : 'controlling:schedule.new',
                )
            "
            :save="$t('core:common.save')"
            :processing="form.processing"
            @submit="save"
        >
            <SelectField
                v-model="form.report"
                name="report"
                :label="$t('controlling:reports.choose')"
                :options="reports.map((r) => ({ value: r.key, text: r.name }))"
                :errors="form.errors"
            />
            <SelectField
                v-if="targets.length"
                v-model="form.only_for"
                name="only_for"
                :label="$t('controlling:cards.of_label')"
                :options="[
                    { value: '', text: $t('controlling:cards.of_all') },
                    ...targets,
                ]"
                :errors="form.errors"
            />
            <SelectField
                v-model="form.period"
                name="period"
                :label="$t('controlling:cards.period_label')"
                :options="
                    periods.map((p) => ({
                        value: p,
                        text: $t(`controlling:cards.period.${p}`),
                    }))
                "
                :errors="form.errors"
            />
            <SelectField
                v-if="attached.includes(form.report)"
                v-model="form.file_format"
                name="file_format"
                :label="$t('controlling:schedule.format')"
                :options="[
                    {
                        value: 'xlsx',
                        text: $t('controlling:reports.as_sheet'),
                    },
                    { value: 'pdf', text: $t('controlling:reports.as_pdf') },
                ]"
                :errors="form.errors"
            />
            <p v-else class="text-sm" data-test="link-only">
                {{ $t('controlling:schedule.link_only') }}
            </p>
            <SelectField
                v-model="form.every"
                name="every"
                :label="$t('controlling:schedule.every')"
                :options="
                    ['week', 'month', 'workday3'].map((e) => ({
                        value: e,
                        text: $t(`controlling:schedule.every.${e}`),
                    }))
                "
                :errors="form.errors"
            />
            <SelectField
                v-if="form.every === 'week'"
                v-model="form.weekday"
                name="weekday"
                :label="$t('controlling:schedule.weekday')"
                :options="
                    [1, 2, 3, 4, 5, 6, 7].map((d) => ({
                        value: String(d),
                        text: $t(`controlling:schedule.weekday.${d}`),
                    }))
                "
                :errors="form.errors"
            />
            <SelectField
                v-if="form.every === 'month'"
                v-model="form.monthday"
                name="monthday"
                :label="$t('controlling:schedule.monthday')"
                :hint="$t('controlling:schedule.monthday_help')"
                :options="
                    Array.from({ length: 31 }, (_, i) => ({
                        value: String(i + 1),
                        text: String(i + 1),
                    }))
                "
                :errors="form.errors"
            />
            <SelectField
                v-model="form.at_time"
                name="at_time"
                :label="$t('controlling:schedule.at')"
                :hint="$t('controlling:schedule.at_help')"
                :options="times.map((at) => ({ value: at, text: at }))"
                :errors="form.errors"
            />
            <label
                class="flex items-center gap-2 text-sm pointer-coarse:min-h-10"
                ><input
                    v-model="form.send_empty"
                    type="checkbox"
                    class="size-4"
                />{{ $t('controlling:schedule.send_empty') }}</label
            >
            <div class="sm:col-span-2">
                <PeoplePicker
                    v-model="form.people"
                    :legend="$t('controlling:schedule.to')"
                    :people="people"
                />
                <InputError :message="form.errors.people" />
            </div>
        </FormDialog>

        <Dialog
            :open="removing !== null"
            @update:open="(is) => !is && (removing = null)"
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{{
                        $t('controlling:schedule.remove')
                    }}</DialogTitle>
                    <DialogDescription>{{
                        $t('controlling:schedule.remove_ask')
                    }}</DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="ghost" @click="removing = null">{{
                        $t('core:common.cancel')
                    }}</Button>
                    <Button
                        variant="destructive"
                        data-test="yes"
                        @click="remove"
                        >{{ $t('controlling:schedule.remove') }}</Button
                    >
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>
