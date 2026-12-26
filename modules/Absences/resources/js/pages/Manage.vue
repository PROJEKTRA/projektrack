<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AbsenceController from '@/actions/Modules/Absences/Http/AbsenceController';
import AllowanceController from '@/actions/Modules/Absences/Http/AllowanceController';
import UsualTimesController from '@/actions/Modules/Absences/Http/UsualTimesController';
import FormDialog from '@/components/FormDialog.vue';
import ScrollCue from '@/components/ScrollCue.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import AbsenceTabs from '../components/AbsenceTabs.vue';
import { formatAmount, formatHalves, hoursText, parseHalves } from '../halves';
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
    /** Beside the half days, when there are hours (S-1854). */
    minutes?: Record<string, number>;
};

type Carried = {
    id: string;
    name: string;
    carried: number;
    carries: number;
    /** In requests of the year before nobody decided on. */
    waiting: number;
    done: boolean;
    /** Whether there is a year before to carry from. */
    known: boolean;
    by_hand: boolean;
    came: string | null;
    overdrawn: number;
    /** Beside the half days, when there are hours (S-1854). */
    minutes?: Record<string, number>;
};

const props = defineProps<{
    year: number;
    people: Person[];
    regions: string[];
    companyRegion: string;
    accrues: boolean;
    /** Most days taken along into the next year; null for all. */
    carryCap: number | null;
    /** Half days of the carry-over into this year, by person (S-1846). */
    carryOver: Carried[];
    /** Whether the year may be carried into yet, and whether the year before still runs. */
    carryOpen: boolean;
    carryEarly: boolean;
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
const asking = ref(false);
const carry = useForm({ year: props.year });
type Amount = 'carried' | 'carries' | 'waiting' | 'overdrawn';
const beside = (p: Carried, of: Amount): number => p.minutes?.[of] ?? 0;
const has = (p: Carried, of: Amount): boolean => p[of] > 0 || beside(p, of) > 0;
const amount = (p: Carried, of: Amount): string =>
    formatAmount(p[of], beside(p, of));
/** Above zero when more would go over than did. */
const change = (p: Carried): number =>
    p.carries - p.carried || beside(p, 'carries') - beside(p, 'carried');
const waiting = computed(() =>
    props.carryOver.filter((p) => has(p, 'waiting')),
);
const leftOut = computed(() => waiting.value.filter((p) => p.done));
// Since the carry-over more is left, or less: days taken after it would count twice.
const changes = computed(() =>
    [
        {
            key: 'less',
            people: props.carryOver.filter((p) => p.done && change(p) < 0),
        },
        {
            key: 'more',
            people: props.carryOver.filter((p) => p.done && change(p) > 0),
        },
    ].filter((group) => group.people.length > 0),
);
const going = computed(() => props.carryOver.filter((p) => has(p, 'carries')));
const sum = computed(() =>
    formatAmount(
        going.value.reduce((all, p) => all + p.carries, 0),
        going.value.reduce((all, p) => all + beside(p, 'carries'), 0),
    ),
);
/** What to look at before the carry-over runs for everybody. */
const notes = computed(() =>
    (
        [
            {
                key: 'waiting',
                people: waiting.value,
                says: (p: Carried) => amount(p, 'waiting'),
            },
            {
                key: 'by_hand',
                people: props.carryOver.filter((p) => p.by_hand),
                says: (p: Carried) =>
                    t('absences:carry.more_change', {
                        from: amount(p, 'carried'),
                        to: amount(p, 'carries'),
                    }),
            },
            {
                key: 'came',
                people: props.carryOver.filter(
                    (p) => p.came && has(p, 'carries'),
                ),
                says: (p: Carried) => amount(p, 'carries'),
            },
            {
                key: 'overdrawn',
                people: props.carryOver.filter((p) => has(p, 'overdrawn')),
                says: (p: Carried) => amount(p, 'overdrawn'),
            },
            {
                key: 'later',
                people: props.carryOver.filter((p) => !p.known),
                says: null,
            },
        ] as {
            key: string;
            people: Carried[];
            says: ((p: Carried) => string) | null;
        }[]
    ).filter((note) => note.people.length > 0),
);
const carryError = computed(() => {
    const e = carry.errors as Record<string, string | undefined>;

    return e.people ?? e.year;
});

function carryNow(only?: string): void {
    carry
        .transform(() => ({
            year: props.year,
            ...(only ? { people: [only] } : {}),
        }))
        .post(AllowanceController.carry.url(), {
            preserveScroll: true,
            onSuccess: () => (asking.value = false),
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
                v-if="carryOpen"
                size="sm"
                variant="ghost"
                data-test="carry-over"
                @click="asking = true"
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

        <section
            v-if="changes.length || leftOut.length"
            class="space-y-3 rounded-lg border p-4 text-sm"
            data-test="carry-rest"
        >
            <InputError :message="carryError" />
            <div
                v-for="group in changes"
                :key="group.key"
                class="space-y-2"
                :data-test="`carry-${group.key}-list`"
            >
                <h2 class="font-medium">
                    {{
                        $t(`absences:carry.${group.key}_title`, {
                            year: String(year - 1),
                        })
                    }}
                </h2>
                <p class="text-muted-foreground">
                    {{ $t(`absences:carry.${group.key}_hint`) }}
                </p>
                <ul class="divide-y">
                    <li
                        v-for="p in group.people"
                        :key="p.id"
                        class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 py-2"
                    >
                        <span
                            ><bdi>{{ p.name }}</bdi
                            >:
                            {{
                                $t('absences:carry.more_change', {
                                    from: amount(p, 'carried'),
                                    to: amount(p, 'carries'),
                                })
                            }}</span
                        >
                        <Button
                            size="sm"
                            variant="secondary"
                            :data-test="`carry-${group.key}`"
                            :disabled="carry.processing"
                            :aria-label="`${$t(`absences:carry.${group.key}_do`)}: ${p.name}`"
                            @click="carryNow(p.id)"
                            >{{ $t(`absences:carry.${group.key}_do`) }}</Button
                        >
                    </li>
                </ul>
            </div>
            <p v-if="leftOut.length" data-test="carry-left-out">
                {{
                    $t('absences:carry.waiting_title', {
                        year: String(year - 1),
                    })
                }}:
                <template v-for="(p, i) in leftOut" :key="p.id"
                    ><template v-if="i">, </template
                    ><bdi
                        >{{ p.name }} {{ amount(p, 'waiting') }}</bdi
                    ></template
                >.
                <Link
                    v-if="tabs.approve"
                    :href="AbsenceController.approvals()"
                    class="inline-block py-1 underline underline-offset-4"
                    >{{ $t('absences:carry.waiting_link') }}</Link
                >
            </p>
        </section>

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
                                figure === 'left' &&
                                (p.left < 0 || (p.minutes?.left ?? 0) < 0)
                                    ? 'font-medium text-destructive'
                                    : ''
                            "
                        >
                            <bdi>{{
                                formatAmount(
                                    p[figure] ?? 0,
                                    p.minutes?.[figure],
                                )
                            }}</bdi>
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
        <p
            v-if="editing?.minutes?.carried"
            class="text-sm sm:col-span-2"
            data-test="hours-stay"
        >
            {{
                $t('absences:manage.hours_stay', {
                    hours: hoursText(editing.minutes.carried),
                })
            }}
        </p>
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
            :hint="
                form.approver_id === 'project_lead'
                    ? $t('absences:manage.lead_hint')
                    : undefined
            "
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
        v-model:open="asking"
        :title="$t('absences:carry.title', { year: String(year - 1) })"
        :description="
            carryCap === null
                ? $t('absences:carry.all')
                : $t('absences:carry.capped', { days: carryCap })
        "
        :save="$t('absences:carry.do')"
        :processing="carry.processing"
        @submit="carryNow()"
    >
        <div class="space-y-4 text-sm sm:col-span-2">
            <p class="font-medium" data-test="carry-sum">
                {{
                    $t('absences:carry.sum', {
                        days: sum,
                        people: going.length,
                    })
                }}
            </p>
            <p v-if="carryEarly" role="note" data-test="carry-early">
                {{ $t('absences:carry.early', { year: String(year - 1) }) }}
            </p>
            <InputError :message="carryError" />
            <div
                v-for="note in notes"
                :key="note.key"
                class="space-y-2"
                :data-test="`carry-${note.key}`"
            >
                <p class="font-medium">
                    {{
                        $t(`absences:carry.${note.key}_title`, {
                            year: String(year - 1),
                        })
                    }}
                </p>
                <ul class="max-h-60 divide-y overflow-y-auto rounded-lg border">
                    <li
                        v-for="p in note.people"
                        :key="p.id"
                        class="flex justify-between gap-4 px-3 py-2"
                    >
                        <bdi>{{ p.name }}</bdi>
                        <bdi v-if="note.says" class="tabular-nums">{{
                            note.says(p)
                        }}</bdi>
                    </li>
                </ul>
                <p v-if="note.key !== 'by_hand'" class="text-muted-foreground">
                    {{
                        $t(`absences:carry.${note.key}_hint`, {
                            year: String(year - 1),
                        })
                    }}
                </p>
                <Link
                    v-if="note.key === 'waiting' && tabs.approve"
                    :href="AbsenceController.approvals()"
                    class="inline-block py-2 underline underline-offset-4"
                    >{{ $t('absences:carry.waiting_link') }}</Link
                >
            </div>
        </div>
    </FormDialog>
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
