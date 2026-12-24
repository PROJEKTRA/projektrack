<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import TimesheetTabs from '../components/TimesheetTabs.vue';
import { booked } from '../rows';
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import RecurringBookingController from '@/actions/Modules/Timesheets/Http/RecurringBookingController';
import TimesheetController from '@/actions/Modules/Timesheets/Http/TimesheetController';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatHours, parseHours } from '@/lib/hours';

type Proposal = {
    rule_id: string;
    date: string;
    package: string;
    project: string;
    minutes: number;
    description: string | null;
    role: string | null;
    role_gone: boolean;
    role_off?: boolean;
};

const props = defineProps<{
    rules: {
        id: string;
        package: string;
        days: number[];
        minutes: number;
        description: string | null;
        valid_from: string;
        valid_to: string | null;
        role: string | null;
        /** The job was taken away: nothing is booked any more. */
        role_gone: boolean;
        role_off?: boolean;
    }[];
    proposals: Proposal[];
    /** A package once, or once for each job of the person. */
    packages: { value: string; text: string }[];
    today: string;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('timesheets:title'), href: TimesheetController.index() },
            {
                title: t('timesheets:recurring.title'),
                href: RecurringBookingController.index(),
            },
        ],
    }),
});

const key = (p: Proposal) => `${p.rule_id} ${p.date}`;
const chosen = ref<string[]>([]);
// All are chosen at first: the usual answer is yes to everything that can be booked.
watch(
    () => props.proposals,
    (list) => (chosen.value = list.filter((p) => !p.role_gone).map(key)),
    { immediate: true },
);

const answers = useForm({
    items: [] as { rule_id: string; date: string }[],
    book: true,
});

function answer(book: boolean): void {
    answers.items = props.proposals
        .filter((p) => chosen.value.includes(key(p)))
        .map((p) => ({ rule_id: p.rule_id, date: p.date }));
    answers.book = book;
    answers.post(RecurringBookingController.answer.url(), {
        preserveScroll: true,
    });
}

const open = ref(false);
const form = useForm({
    row: props.packages[0]?.value ?? '',
    days: [1, 2, 3, 4, 5],
    hours: '0:15',
    description: '',
    valid_from: props.today,
    valid_to: '',
});
const errorsOf = (f: { errors: unknown }) =>
    f.errors as Record<string, string | undefined>;
const errors = computed<Record<string, string | undefined>>(() => ({
    ...errorsOf(form),
    // A job taken away meanwhile is said at the same field.
    work_package_id:
        errorsOf(form).work_package_id ?? errorsOf(form).job_role_id,
    hours: errorsOf(form).minutes,
}));

function save(): void {
    form.transform(({ row, hours, ...data }) => ({
        ...data,
        ...booked(row),
        minutes: parseHours(hours),
    })).post(RecurringBookingController.store.url(), {
        preserveScroll: true,
        onSuccess: () => {
            open.value = false;
            form.reset('description');
        },
    });
}
</script>

<template>
    <Head :title="$t('timesheets:recurring.title')" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="$t('timesheets:recurring.title')"
                :description="$t('timesheets:recurring.description')"
            />
        </div>
        <TimesheetTabs current="recurring" />
        <Button
            :disabled="packages.length === 0"
            data-test="new-recurring-booking"
            @click="open = true"
            >{{ $t('timesheets:recurring.new') }}</Button
        >

        <p
            v-if="packages.length === 0"
            class="text-sm text-muted-foreground"
            data-test="no-packages-hint"
        >
            {{ $t('timesheets:recurring.no_packages') }}
        </p>

        <section class="space-y-4">
            <h2 class="font-medium">
                {{ $t('timesheets:recurring.proposals') }}
            </h2>
            <p v-if="proposals.length === 0" class="text-muted-foreground">
                {{ $t('timesheets:recurring.no_proposals') }}
            </p>
            <template v-else>
                <ul class="divide-y rounded-lg border text-sm">
                    <li v-for="p in proposals" :key="key(p)">
                        <label class="flex items-start gap-3 px-3 py-2"
                            ><input
                                v-model="chosen"
                                class="mt-1"
                                type="checkbox"
                                :value="key(p)"
                            /><span
                                ><bdi>{{ formatDay(p.date) }}</bdi
                                >, <bdi>{{ formatHours(p.minutes) }}</bdi>,
                                <bdi>{{ p.project }}: {{ p.package }}</bdi>
                                <bdi v-if="p.role">, {{ p.role }}</bdi>
                                <bdi
                                    v-if="p.description"
                                    class="block text-muted-foreground"
                                    >{{ p.description }}</bdi
                                >
                                <span
                                    v-if="p.role_gone"
                                    class="block text-destructive"
                                    data-test="proposal-role-gone"
                                    >{{
                                        $t(
                                            p.role_off
                                                ? 'timesheets:recurring.role_off'
                                                : 'timesheets:recurring.role_gone',
                                            {
                                                role: p.role ?? '',
                                            },
                                        )
                                    }}</span
                                ></span
                            ></label
                        >
                    </li>
                </ul>
                <div class="flex flex-wrap gap-2">
                    <Button
                        :disabled="chosen.length === 0 || answers.processing"
                        data-test="book-proposals"
                        @click="answer(true)"
                        >{{ $t('timesheets:recurring.book') }}</Button
                    >
                    <Button
                        variant="secondary"
                        :disabled="chosen.length === 0 || answers.processing"
                        @click="answer(false)"
                        >{{ $t('timesheets:recurring.drop') }}</Button
                    >
                </div>
                <InputError :message="Object.values(errorsOf(answers))[0]" />
            </template>
        </section>

        <section v-if="rules.length > 0" class="space-y-4">
            <h2 class="font-medium">{{ $t('timesheets:recurring.rules') }}</h2>
            <ul class="divide-y rounded-lg border text-sm">
                <li
                    v-for="r in rules"
                    :key="r.id"
                    class="flex flex-wrap items-center justify-between gap-2 px-3 py-2"
                >
                    <span
                        ><bdi>{{ r.package }}</bdi
                        >,
                        <template v-if="r.role"
                            ><bdi>{{ r.role }}</bdi
                            >, </template
                        ><bdi>{{ formatHours(r.minutes) }}</bdi
                        >,
                        {{
                            r.days
                                .map((d) => $t(`timesheets:recurring.day.${d}`))
                                .join(' ')
                        }}
                        <bdi v-if="r.valid_to" class="text-muted-foreground"
                            >{{ formatDay(r.valid_from) }} -
                            {{ formatDay(r.valid_to) }}</bdi
                        >
                        <bdi
                            v-if="r.description"
                            class="block text-muted-foreground"
                            >{{ r.description }}</bdi
                        >
                        <span
                            v-if="r.role_gone"
                            class="block text-destructive"
                            data-test="rule-role-gone"
                            >{{
                                $t(
                                    r.role_off
                                        ? 'timesheets:recurring.role_off'
                                        : 'timesheets:recurring.role_gone',
                                    {
                                        role: r.role ?? '',
                                    },
                                )
                            }}</span
                        ></span
                    >
                    <Button
                        size="sm"
                        variant="ghost"
                        :aria-label="`${$t('timesheets:recurring.remove')}: ${r.package}`"
                        @click="
                            router.delete(
                                RecurringBookingController.destroy.url(r.id),
                                { preserveScroll: true },
                            )
                        "
                        >{{ $t('timesheets:recurring.remove') }}</Button
                    >
                </li>
            </ul>
        </section>
    </div>

    <FormDialog
        v-model:open="open"
        :title="$t('timesheets:recurring.new')"
        :description="$t('timesheets:recurring.new_hint')"
        :save="$t('timesheets:recurring.save')"
        :processing="form.processing"
        @submit="save"
    >
        <SelectField
            v-model="form.row"
            class="sm:col-span-2"
            name="work_package_id"
            :label="$t('timesheets:work_package')"
            :errors="errors"
            :options="packages"
        />
        <fieldset class="space-y-1.5 sm:col-span-2">
            <legend class="text-sm font-medium">
                {{ $t('timesheets:recurring.days') }}
            </legend>
            <div class="flex flex-wrap gap-4">
                <label
                    v-for="d in 7"
                    :key="d"
                    class="flex items-center gap-1.5 text-sm"
                    ><input v-model="form.days" type="checkbox" :value="d" />{{
                        $t(`timesheets:recurring.day.${d}`)
                    }}</label
                >
            </div>
            <InputError :message="errors.days" />
        </fieldset>
        <TextField
            v-model="form.hours"
            name="hours"
            :label="$t('timesheets:field.hours')"
            :errors="errors"
            required
        />
        <TextField
            v-model="form.description"
            name="description"
            :maxlength="500"
            :label="$t('timesheets:field.note')"
            :errors="errors"
        />
        <TextField
            v-model="form.valid_from"
            name="valid_from"
            type="date"
            :label="$t('timesheets:recurring.valid_from')"
            :errors="errors"
            required
        />
        <TextField
            v-model="form.valid_to"
            name="valid_to"
            type="date"
            :label="$t('timesheets:recurring.valid_to')"
            :errors="errors"
        />
    </FormDialog>
</template>
