<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AllowanceController from '@/actions/Modules/Absences/Http/AllowanceController';
import UsualTimesController from '@/actions/Modules/Absences/Http/UsualTimesController';
import FormDialog from '@/components/FormDialog.vue';
import ScrollCue from '@/components/ScrollCue.vue';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import AbsenceTabs from '../components/AbsenceTabs.vue';
import { formatHalves, parseHalves } from '../halves';
import YearSwitch from '../components/YearSwitch.vue';

type Person = {
    id: string;
    name: string;
    region: string | null;
    approver_id: string | null;
    entitled: number;
    carried: number;
    approved: number;
    requested: number;
    left: number;
    /** Earned so far, when vacation accrues. */
    available?: number;
};

const props = defineProps<{
    year: number;
    people: Person[];
    regions: string[];
    companyRegion: string;
    accrues: boolean;
    /** Most days taken along into the next year; null for all. */
    carryCap: number | null;
    companyDays: { id: string; day: string; name: string }[];
    /** Whether the user may say what counts for everybody. */
    canSetUp: boolean;
    tabs: { request: boolean; approve: boolean; manage: boolean };
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('absences:manage.title'),
                href: AllowanceController.index(),
            },
        ],
    }),
});

const figures = computed(() =>
    (
        [
            'entitled',
            'carried',
            'approved',
            'requested',
            'left',
            'available',
        ] as const
    ).filter((f) => f !== 'available' || props.accrues),
);
const carryOpen = ref(false);
const carry = useForm({ year: props.year });

function carryOver(): void {
    carry
        .transform(() => ({ year: props.year }))
        .post(AllowanceController.carry.url(), {
            onSuccess: () => (carryOpen.value = false),
        });
}

const editing = ref<Person | null>(null);
const open = ref(false);
const form = useForm({
    entitled: '',
    carried: '',
    region: '',
    region_from: '',
    approver_id: '',
});
const names = computed(
    () => new Map(props.people.map((p) => [p.id, p.name] as const)),
);
const local = ref<Record<string, string | undefined>>({});
const errors = computed(() => ({
    ...(form.errors as Record<string, string | undefined>),
    ...local.value,
}));

function edit(person: Person): void {
    editing.value = person;
    form.clearErrors();
    local.value = {};
    form.entitled = formatHalves(person.entitled);
    form.carried = formatHalves(person.carried);
    form.region = person.region ?? '';
    form.region_from = '';
    form.approver_id = person.approver_id ?? '';
    open.value = true;
}

function save(): void {
    const halves = parseHalves(String(form.entitled));
    const carried = parseHalves(String(form.carried));
    local.value = {
        entitled: halves === null ? t('absences:manage.invalid') : undefined,
        carried: carried === null ? t('absences:manage.invalid') : undefined,
    };

    if (editing.value && halves !== null && carried !== null) {
        form.transform((d) => ({
            year: props.year,
            halves,
            carried_halves: carried,
            region: d.region || null,
            region_from: d.region_from || null,
            approver_id: d.approver_id || null,
        })).put(AllowanceController.update.url(editing.value.id), {
            preserveScroll: true,
            onSuccess: () => (open.value = false),
        });
    }
}

const dayOpen = ref(false);
const dayForm = useForm({ day: '', name: '' });
const dayErrors = computed(
    () => dayForm.errors as Record<string, string | undefined>,
);

function addDay(): void {
    dayForm.post(AllowanceController.storeDay.url(), {
        preserveScroll: true,
        onSuccess: () => {
            dayOpen.value = false;
            dayForm.reset();
        },
    });
}
</script>

<template>
    <Head :title="$t('absences:manage.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="`${$t('absences:manage.title')} ${year}`"
            :description="$t('absences:manage.description')"
        />
        <AbsenceTabs :tabs="tabs" current="manage" />
        <div class="flex flex-wrap gap-2">
            <YearSwitch
                :year="year"
                :href="(y) => AllowanceController.index({ query: { year: y } })"
            />
            <Button
                size="sm"
                variant="ghost"
                data-test="carry-over"
                @click="carryOpen = true"
                >{{
                    $t('absences:carry.title', { year: String(year - 1) })
                }}</Button
            >
            <Button v-if="canSetUp" size="sm" variant="ghost" as-child>
                <Link :href="UsualTimesController.index()">{{
                    $t('absences:usual.title')
                }}</Link>
            </Button>
        </div>

        <ScrollCue>
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            scope="col"
                            class="sticky start-0 z-10 bg-muted px-3 py-2 text-start font-medium whitespace-nowrap"
                        >
                            {{ $t('absences:field.person') }}
                        </th>
                        <th
                            scope="col"
                            class="px-3 py-2 text-start font-medium whitespace-nowrap"
                        >
                            {{ $t('absences:field.region') }}
                        </th>
                        <th
                            scope="col"
                            class="px-3 py-2 text-start font-medium whitespace-nowrap"
                        >
                            {{ $t('absences:field.approver') }}
                        </th>
                        <th
                            v-for="figure in figures"
                            :key="figure"
                            scope="col"
                            class="px-3 py-2 text-end font-medium whitespace-nowrap"
                        >
                            {{ $t(`absences:balance.${figure}`) }}
                        </th>
                        <th scope="col">
                            <span class="sr-only">{{
                                $t('absences:field.actions')
                            }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="p in people" :key="p.id" class="border-t">
                        <th
                            scope="row"
                            class="sticky start-0 z-10 bg-background px-3 py-2 text-start font-normal whitespace-nowrap"
                        >
                            <bdi>{{ p.name }}</bdi>
                        </th>
                        <td class="px-3 py-2 whitespace-nowrap">
                            {{
                                $t(
                                    `absences:region.${p.region ?? companyRegion}`,
                                )
                            }}
                        </td>
                        <td class="px-3 py-2 whitespace-nowrap">
                            <template v-if="p.approver_id === 'project_lead'">{{
                                $t('absences:manage.lead')
                            }}</template><bdi v-else>{{
                                names.get(p.approver_id ?? '')
                            }}</bdi>
                        </td>
                        <td
                            v-for="figure in figures"
                            :key="figure"
                            class="px-3 py-2 text-end whitespace-nowrap tabular-nums"
                            :class="
                                figure === 'left' && p.left < 0
                                    ? 'font-medium text-destructive'
                                    : ''
                            "
                        >
                            <bdi>{{ formatHalves(p[figure] ?? 0) }}</bdi>
                        </td>
                        <td class="px-3 py-2 text-end">
                            <Button
                                size="sm"
                                variant="ghost"
                                data-test="edit-person"
                                @click="edit(p)"
                                >{{ $t('absences:manage.edit') }}</Button
                            >
                        </td>
                    </tr>
                </tbody>
            </table>
        </ScrollCue>

        <section class="space-y-2" data-test="company-days">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="font-medium">
                    {{ $t('absences:company_days.title') }}
                </h2>
                <Button
                    size="sm"
                    variant="secondary"
                    data-test="add-day"
                    @click="dayOpen = true"
                    >{{ $t('absences:company_days.add') }}</Button
                >
            </div>
            <p class="text-sm text-muted-foreground">
                {{ $t('absences:company_days.description') }}
            </p>
            <p v-if="companyDays.length === 0" class="text-sm">
                {{ $t('absences:company_days.empty') }}
            </p>
            <ul v-else class="divide-y rounded-lg border text-sm">
                <li
                    v-for="d in companyDays"
                    :key="d.id"
                    class="flex items-center justify-between gap-4 px-3 py-2"
                >
                    <span
                        ><bdi>{{ formatDay(d.day) }}</bdi
                        >: <bdi>{{ d.name }}</bdi></span
                    >
                    <Button
                        size="sm"
                        variant="ghost"
                        :aria-label="`${$t('absences:company_days.remove')}: ${d.name}`"
                        @click="
                            router.delete(
                                AllowanceController.destroyDay.url(d.id),
                                { preserveScroll: true },
                            )
                        "
                        >{{ $t('absences:company_days.remove') }}</Button
                    >
                </li>
            </ul>
        </section>
    </div>

    <FormDialog
        v-model:open="open"
        :title="`${editing?.name ?? ''} ${year}`"
        :save="$t('absences:save')"
        :processing="form.processing"
        @submit="save"
    >
        <TextField
            v-model="form.entitled"
            name="entitled"
            :label="$t('absences:balance.entitled')"
            :errors="errors"
            required
        />
        <TextField
            v-model="form.carried"
            name="carried"
            :label="$t('absences:balance.carried')"
            :errors="errors"
            required
        />
        <SelectField
            v-model="form.region"
            name="region"
            :label="$t('absences:field.region')"
            :errors="errors"
            :options="[
                {
                    value: '',
                    text: $t('absences:region_company', {
                        region: $t(`absences:region.${companyRegion}`),
                    }),
                },
                ...regions.map((value) => ({
                    value,
                    text: $t(`absences:region.${value}`),
                })),
            ]"
        />
        <TextField
            v-if="form.region !== (editing?.region ?? '') || errors.region_from"
            v-model="form.region_from"
            name="region_from"
            type="date"
            :label="$t('absences:usual.region_from')"
            :errors="errors"
        />
        <SelectField
            v-model="form.approver_id"
            name="approver_id"
            :label="$t('absences:field.approver')"
            :errors="errors"
            :options="[
                { value: '', text: $t('absences:manage.no_approver') },
                { value: 'project_lead', text: $t('absences:manage.lead') },
                ...people
                    .filter((p) => p.id !== editing?.id)
                    .map((p) => ({ value: p.id, text: p.name })),
            ]"
        />
    </FormDialog>
    <FormDialog
        v-model:open="carryOpen"
        :title="$t('absences:carry.title', { year: String(year - 1) })"
        :description="
            carryCap === null
                ? $t('absences:carry.all')
                : $t('absences:carry.capped', { days: carryCap })
        "
        :save="$t('absences:carry.do')"
        :processing="carry.processing"
        @submit="carryOver"
    />
    <FormDialog
        v-model:open="dayOpen"
        :title="$t('absences:company_days.add')"
        :save="$t('absences:save')"
        :processing="dayForm.processing"
        @submit="addDay"
    >
        <TextField
            v-model="dayForm.day"
            name="day"
            type="date"
            :label="$t('absences:field.day')"
            :errors="dayErrors"
            required
        />
        <TextField
            v-model="dayForm.name"
            name="name"
            :maxlength="120"
            :label="$t('absences:field.name')"
            :errors="dayErrors"
            required
        />
    </FormDialog>
</template>
