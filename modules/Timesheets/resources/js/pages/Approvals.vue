<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ApprovalController from '@/actions/Modules/Timesheets/Http/ApprovalController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { formatDay, formatMonth } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';

const props = defineProps<{
    /** Whom and which month there is something of to decide on. */
    people: { value: string; text: string }[];
    months: string[];
    filters: { person: string; month: string };
    /** Entries beyond those shown; they cannot be decided unseen. */
    left: number;
    /** When the list was read; what is handed in again later is not decided with it. */
    seen: string;
    entries: {
        id: string;
        date: string;
        user: string;
        project: string;
        package: string;
        duration_minutes: number;
        billable_minutes: number;
        description: string | null;
        rate_by_hand: boolean;
        role?: string | null;
        /** The person the user decides for as a deputy (S-1844). */
        for?: string | null;
    }[];
    /** Whose deputy the user is today. */
    standsFor?: { name: string; until: string }[];
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('timesheets:approvals.title'),
                href: ApprovalController.index(),
            },
        ],
    }),
});

const chosen = ref<string[]>([]);
const filters = ref({ ...props.filters });
// Another list is on the page: what was chosen in the one before is not decided with it.
watch(
    () => props.filters,
    (now) => {
        filters.value = { ...now };
        chosen.value = [];
    },
);
const query = (values: typeof props.filters) => ({
    person: values.person || undefined,
    month: values.month || undefined,
});

function filter(): void {
    router.get(ApprovalController.index.url(), query(filters.value), {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}

const minutes = computed(() =>
    props.entries.reduce((sum, e) => sum + e.duration_minutes, 0),
);
const form = useForm({
    ids: [] as string[],
    decision: 'approve',
    reason: '',
    seen: '',
});
const all = computed({
    get: () =>
        props.entries.length > 0 &&
        chosen.value.length === props.entries.length,
    set: (on: boolean) =>
        (chosen.value = on ? props.entries.map((e) => e.id) : []),
});

function decide(decision: string): void {
    form.ids = chosen.value;
    form.decision = decision;
    form.seen = props.seen;
    form.post(ApprovalController.decide.url({ query: query(props.filters) }), {
        preserveScroll: true,
        onSuccess: () => {
            chosen.value = [];
            form.reset();
        },
    });
}
</script>

<template>
    <Head :title="$t('timesheets:approvals.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('timesheets:approvals.title')"
            :description="$t('timesheets:approvals.description')"
        />

        <p
            v-if="standsFor && standsFor.length > 0"
            class="rounded-lg border p-4 text-sm"
            role="status"
            data-test="stands-for"
        >
            {{
                $t('timesheets:approvals.stands_for', {
                    people: standsFor
                        .map((s) => `${s.name} (${formatDay(s.until)})`)
                        .join(', '),
                })
            }}
        </p>

        <form
            v-if="people.length > 0"
            class="grid gap-4 sm:max-w-xl sm:grid-cols-2"
            @submit.prevent
        >
            <SelectField
                v-model="filters.person"
                name="person"
                :label="$t('timesheets:field.user')"
                :errors="{}"
                :options="[
                    { value: '', text: $t('timesheets:approvals.all_people') },
                    ...people,
                ]"
                @change="filter"
            />
            <SelectField
                v-model="filters.month"
                name="month"
                :label="$t('timesheets:approvals.month')"
                :errors="{}"
                :options="[
                    { value: '', text: $t('timesheets:approvals.all_months') },
                    ...months.map((m) => ({ value: m, text: formatMonth(m) })),
                ]"
                @change="filter"
            />
        </form>

        <p v-if="entries.length === 0" class="text-muted-foreground">
            {{ $t('timesheets:approvals.empty') }}
        </p>
        <template v-else>
            <p class="font-medium" data-test="approvals-sum">
                {{
                    $t('timesheets:approvals.sum', {
                        count: entries.length,
                        hours: formatHours(minutes),
                    })
                }}
            </p>
            <p v-if="left > 0" role="status" data-test="approvals-left">
                {{ $t('timesheets:approvals.left', { count: left }) }}
            </p>
            <div class="relative overflow-x-auto rounded-lg border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th scope="col" class="px-3 py-2">
                                <input
                                    v-model="all"
                                    type="checkbox"
                                    :aria-label="
                                        $t('timesheets:approvals.select_all')
                                    "
                                    data-test="select-all"
                                />
                            </th>
                            <th
                                v-for="column in [
                                    'user',
                                    'date',
                                    'project',
                                    'package',
                                    'hours',
                                    'billable',
                                    'note',
                                ]"
                                :key="column"
                                scope="col"
                                class="px-3 py-2 text-start font-medium"
                            >
                                {{ $t(`timesheets:field.${column}`) }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="e in entries" :key="e.id" class="border-t">
                            <td class="px-3 py-2 text-center">
                                <input
                                    v-model="chosen"
                                    type="checkbox"
                                    :value="e.id"
                                    :aria-label="
                                        $t('timesheets:approvals.select')
                                    "
                                />
                            </td>
                            <td class="px-3 py-2">
                                <bdi>{{ e.user }}</bdi>
                                <span
                                    v-if="e.for"
                                    class="block text-xs"
                                    data-test="entry-for"
                                    >{{
                                        $t('timesheets:approvals.for', {
                                            name: e.for,
                                        })
                                    }}</span
                                >
                            </td>
                            <td class="px-3 py-2">
                                <bdi>{{ formatDay(e.date) }}</bdi>
                            </td>
                            <td class="px-3 py-2">
                                <bdi>{{ e.project }}</bdi>
                            </td>
                            <td class="px-3 py-2">
                                <bdi>{{ e.package }}</bdi>
                                <bdi
                                    v-if="e.role"
                                    class="block text-xs font-medium"
                                    data-test="entry-role"
                                    >{{ e.role }}</bdi
                                >
                            </td>
                            <td class="px-3 py-2 tabular-nums">
                                {{ formatHours(e.duration_minutes) }}
                            </td>
                            <td class="px-3 py-2 tabular-nums">
                                {{ formatHours(e.billable_minutes) }}
                            </td>
                            <td class="px-3 py-2">
                                <bdi>{{ e.description }}</bdi>
                                <p v-if="e.rate_by_hand" class="font-medium">
                                    {{
                                        $t('timesheets:approvals.rate_by_hand')
                                    }}
                                </p>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div class="flex flex-wrap items-start gap-2">
                <Button
                    :disabled="chosen.length === 0 || form.processing"
                    data-test="approve"
                    @click="decide('approve')"
                    >{{ $t('timesheets:approvals.approve') }}</Button
                >
                <div class="grid gap-1">
                    <Input
                        v-model="form.reason"
                        class="w-72"
                        maxlength="500"
                        dir="auto"
                        :placeholder="$t('timesheets:approvals.reason')"
                        :aria-label="$t('timesheets:approvals.reason')"
                    />
                    <!-- A locked month is refused under "date". -->
                    <InputError
                        :message="
                            form.errors.reason ??
                            (form.errors as Record<string, string>).date
                        "
                    />
                </div>
                <Button
                    variant="secondary"
                    :disabled="chosen.length === 0 || form.processing"
                    data-test="reject"
                    @click="decide('reject')"
                    >{{ $t('timesheets:approvals.reject') }}</Button
                >
            </div>
        </template>
    </div>
</template>
