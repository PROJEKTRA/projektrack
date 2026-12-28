<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import OvertimeController from '@/actions/Modules/Absences/Http/OvertimeController';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';
import AbsenceTabs from '../components/AbsenceTabs.vue';

type Person = {
    id: string;
    name: string;
    status: string | null;
    rule: string | null;
    valid_from: string | null;
};

const props = defineProps<{
    from: string;
    to: string;
    today: string;
    rows: {
        person: string;
        name: string;
        week: string;
        status: string;
        regular: number;
        half: number;
        double: number;
    }[];
    people: Person[];
    statuses: string[];
    rules: string[];
    /** Names of the states in which the federal rule counts, and of those the program does not know. */
    states: { federal: string; unsupported: string };
    tabs: {
        request: boolean;
        approve: boolean;
        manage: boolean;
        time: boolean;
        overtime: boolean;
    };
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('absences:pay.title'),
                href: OvertimeController.index(),
            },
        ],
    }),
});

const from = ref(props.from);
const to = ref(props.to);
const figures = ['regular', 'half', 'double'] as const;
const editing = ref<Person | null>(null);
const form = useForm({ valid_from: '', status: '', rule: '' });
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

function show(): void {
    router.get(
        OvertimeController.index.url(),
        { from: from.value, to: to.value },
        { preserveState: true },
    );
}

function edit(person: Person): void {
    form.clearErrors();
    form.valid_from = props.today;
    form.status = person.status ?? 'nonexempt';
    form.rule = person.rule ?? 'us';
    editing.value = person;
}

function save(): void {
    if (editing.value) {
        form.put(OvertimeController.update.url(editing.value.id), {
            preserveScroll: true,
            onSuccess: () => (editing.value = null),
        });
    }
}
</script>

<template>
    <Head :title="$t('absences:pay.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('absences:pay.title')"
            :description="$t('absences:pay.description')"
        />
        <AbsenceTabs :tabs="tabs" current="overtime" />
        <form class="flex flex-wrap items-end gap-4" @submit.prevent="show">
            <TextField
                v-model="from"
                name="from"
                type="date"
                :label="$t('absences:pay.from')"
                :errors="{}"
                required
            />
            <TextField
                v-model="to"
                name="to"
                type="date"
                :label="$t('absences:pay.to')"
                :errors="{}"
                required
            />
            <Button type="submit" variant="secondary">{{
                $t('absences:pay.show')
            }}</Button>
            <Button as-child variant="ghost"
                ><a
                    :href="
                        OvertimeController.export.url({
                            query: { from: props.from, to: props.to },
                        })
                    "
                    data-test="export-overtime"
                    >{{ $t('absences:pay.export') }}</a
                ></Button
            >
        </form>

        <p v-if="rows.length === 0" class="text-muted-foreground">
            {{ $t('absences:pay.empty') }}
        </p>
        <div v-else class="relative overflow-x-auto rounded-lg border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            v-for="c in ['person', 'week', 'status_label']"
                            :key="c"
                            scope="col"
                            class="px-3 py-2 text-start font-medium"
                        >
                            {{ $t(`absences:pay.${c}`) }}
                        </th>
                        <th
                            v-for="c in figures"
                            :key="c"
                            scope="col"
                            class="px-3 py-2 text-end font-medium"
                        >
                            {{ $t(`absences:pay.${c}`) }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="r in rows"
                        :key="`${r.person}-${r.week}`"
                        class="border-t"
                    >
                        <td class="px-3 py-2">
                            <bdi>{{ r.name }}</bdi>
                        </td>
                        <td class="px-3 py-2">
                            <bdi>{{ formatDay(r.week) }}</bdi>
                        </td>
                        <td class="px-3 py-2">
                            {{ $t(`absences:pay.status.${r.status}`) }}
                        </td>
                        <td
                            v-for="c in figures"
                            :key="c"
                            class="px-3 py-2 text-end tabular-nums"
                        >
                            <bdi>{{ formatHours(r[c]) }}</bdi>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <section class="space-y-2">
            <h2 class="font-medium">{{ $t('absences:pay.people') }}</h2>
            <ul class="divide-y rounded-lg border text-sm">
                <li
                    v-for="p in people"
                    :key="p.id"
                    class="flex flex-wrap items-center justify-between gap-2 px-3 py-2"
                >
                    <span>
                        <bdi>{{ p.name }}</bdi>
                        <span class="block text-muted-foreground">
                            <template v-if="p.status && p.valid_from"
                                >{{ $t(`absences:pay.status.${p.status}`)
                                }}<template v-if="p.rule"
                                    >,
                                    {{
                                        $t(`absences:pay.rule.${p.rule}`)
                                    }}</template
                                >,
                                <bdi>{{
                                    formatDay(p.valid_from)
                                }}</bdi></template
                            >
                            <template v-else>{{
                                $t('absences:pay.not_set')
                            }}</template>
                        </span>
                    </span>
                    <Button
                        size="sm"
                        variant="ghost"
                        :aria-label="`${$t('absences:pay.set')}: ${p.name}`"
                        @click="edit(p)"
                        >{{ $t('absences:pay.set') }}</Button
                    >
                </li>
            </ul>
        </section>
    </div>

    <FormDialog
        :open="editing !== null"
        :title="`${$t('absences:pay.set')}: ${editing?.name ?? ''}`"
        :description="$t('absences:pay.set_hint')"
        :save="$t('absences:save')"
        :processing="form.processing"
        @update:open="editing = null"
        @submit="save"
    >
        <SelectField
            v-model="form.status"
            name="status"
            :label="$t('absences:pay.status_label')"
            :errors="errors"
            :options="
                statuses.map((value) => ({
                    value,
                    text: $t(`absences:pay.status.${value}`),
                }))
            "
        />
        <SelectField
            v-if="form.status === 'nonexempt'"
            v-model="form.rule"
            name="rule"
            :label="$t('absences:pay.rule_label')"
            :errors="errors"
            :options="
                rules.map((value) => ({
                    value,
                    text: $t(`absences:pay.rule.${value}`),
                }))
            "
        />
        <div
            v-if="form.status === 'nonexempt'"
            class="space-y-1 text-sm text-muted-foreground sm:col-span-2"
            data-test="states"
        >
            <p v-if="form.rule === 'us'">
                {{
                    $t('absences:pay.states_federal', {
                        states: states.federal,
                    })
                }}
            </p>
            <p>
                {{
                    $t('absences:pay.states_unsupported', {
                        states: states.unsupported,
                    })
                }}
            </p>
        </div>
        <TextField
            v-model="form.valid_from"
            name="valid_from"
            type="date"
            :label="$t('absences:pay.from')"
            :errors="errors"
            required
        />
    </FormDialog>
</template>
