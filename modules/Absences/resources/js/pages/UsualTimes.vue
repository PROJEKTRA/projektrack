<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import UsualTimesController from '@/actions/Modules/Absences/Http/UsualTimesController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatHours, parseHours } from '@/lib/hours';
import { setup } from '@/routes';
import { week } from '../week';

/*
 * S-1788: which public holidays and which hours count for everybody, each from a day on. Hours that were
 * handed in keep the days they were measured by, so the server refuses an earlier day.
 */
const props = defineProps<{
    region: string;
    regionChanges: { from: string; before: string | null }[];
    weeks: { id: string; valid_from: string; minutes: number[] }[];
    /** Whether the program knows the holidays of the country. */
    known: boolean;
    regions: { value: string; next: { date: string; name: string }[] }[];
    needsDay: boolean;
    suggested: { region: string; week: string };
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('core:setup.title'), href: setup() },
            {
                title: t('absences:usual.title'),
                href: UsualTimesController.index(),
            },
        ],
    }),
});

const holidays = useForm({
    region: props.region,
    region_from: props.suggested.region,
});
const next = computed(
    () => props.regions.find((r) => r.value === holidays.region)?.next ?? [],
);
const before = computed(() => props.regionChanges.at(-1));

function saveRegion(): void {
    holidays
        .transform((d) => (props.needsDay ? d : { region: d.region }))
        .put(UsualTimesController.region.url(), { preserveScroll: true });
}

const hours = useForm({
    valid_from: props.suggested.week,
    days: (props.weeks.at(-1)?.minutes ?? [480, 480, 480, 480, 480, 0, 0]).map(
        formatHours,
    ),
});
const local = ref('');

function saveWeek(): void {
    const minutes = hours.days.map((d) =>
        d.trim() === '' ? 0 : parseHours(d),
    );

    if (minutes.some((m) => m === null || m > 1440)) {
        local.value = t('absences:time.invalid');

        return;
    }

    local.value = '';
    hours
        .transform((d) => ({ valid_from: d.valid_from, minutes }))
        .put(UsualTimesController.week.url(), { preserveScroll: true });
}

const errorsOf = (f: { errors: unknown }) =>
    f.errors as Record<string, string | undefined>;
const refused = ref('');

function remove(id: string): void {
    refused.value = '';
    router.delete(UsualTimesController.destroy.url(id), {
        preserveScroll: true,
        onError: (errors) => (refused.value = errors.valid_from ?? ''),
    });
}
</script>

<template>
    <Head :title="$t('absences:usual.title')" />

    <div class="max-w-2xl space-y-8 px-4 py-6">
        <Heading
            :title="$t('absences:usual.title')"
            :description="$t('absences:usual.description')"
        />

        <form
            class="space-y-4"
            data-test="usual-region"
            @submit.prevent="saveRegion"
        >
            <h2 class="font-medium">{{ $t('absences:field.region') }}</h2>
            <p v-if="!known" class="text-sm text-muted-foreground">
                {{ $t('absences:usual.unknown') }}
            </p>
            <div class="grid gap-6 sm:grid-cols-2">
                <SelectField
                    v-model="holidays.region"
                    name="region"
                    :label="$t('absences:settings.region')"
                    :errors="errorsOf(holidays)"
                    :options="
                        regions.map(({ value }) => ({
                            value,
                            text: $t(`absences:region.${value}`),
                        }))
                    "
                />
                <TextField
                    v-if="needsDay && holidays.region !== region"
                    v-model="holidays.region_from"
                    name="region_from"
                    type="date"
                    :label="$t('absences:time.from')"
                    :errors="errorsOf(holidays)"
                    required
                />
            </div>
            <p
                v-if="next.length > 0"
                role="status"
                class="text-sm text-muted-foreground"
                data-test="next-holidays"
            >
                {{ $t('absences:usual.next') }}
                <template v-for="(day, i) in next" :key="day.date"
                    ><template v-if="i > 0">, </template
                    ><bdi
                        >{{ day.name }} ({{ formatDay(day.date) }})</bdi
                    ></template
                >
            </p>
            <p
                v-if="holidays.region.startsWith('us')"
                class="text-sm text-muted-foreground"
                data-test="us-states"
            >
                {{ $t('absences:usual.us_states') }}
            </p>
            <p
                v-if="before"
                class="text-sm text-muted-foreground"
                data-test="region-before"
            >
                {{
                    $t('absences:usual.before', {
                        date: formatDay(before.from),
                        region: $t(
                            `absences:region.${before.before ?? 'none'}`,
                        ),
                    })
                }}
            </p>
            <Button
                type="submit"
                :disabled="holidays.processing || holidays.region === region"
                data-test="save-region"
                >{{ $t('absences:save') }}</Button
            >
        </form>

        <form
            class="space-y-4"
            data-test="usual-week"
            @submit.prevent="saveWeek"
        >
            <h2 class="font-medium">{{ $t('absences:usual.week') }}</h2>
            <p class="text-sm text-muted-foreground">
                {{ $t('absences:usual.week_help') }}
            </p>
            <ul
                v-if="weeks.length > 0"
                class="divide-y rounded-lg border text-sm"
            >
                <li
                    v-for="w in weeks"
                    :key="w.id"
                    class="flex items-center justify-between gap-4 px-3 py-2"
                >
                    <span
                        >{{ $t('absences:time.from') }}
                        <bdi>{{ formatDay(w.valid_from) }}</bdi>:
                        <bdi>{{ week(w.minutes) }}</bdi></span
                    >
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        :aria-label="`${$t('absences:company_days.remove')}: ${formatDay(w.valid_from)}`"
                        data-test="remove-week"
                        @click="remove(w.id)"
                        >{{ $t('absences:company_days.remove') }}</Button
                    >
                </li>
            </ul>
            <InputError :message="refused" />
            <TextField
                v-model="hours.valid_from"
                name="valid_from"
                type="date"
                :label="$t('absences:time.from')"
                :errors="errorsOf(hours)"
                required
            />
            <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
                <TextField
                    v-for="(_, i) in hours.days"
                    :key="i"
                    v-model="hours.days[i]"
                    :name="`day_${i + 1}`"
                    :label="$t(`absences:time.day.${i + 1}`)"
                    :errors="{}"
                />
            </div>
            <InputError :message="local || errorsOf(hours).minutes" />
            <Button
                type="submit"
                :disabled="hours.processing"
                data-test="save-week"
                >{{ $t('absences:save') }}</Button
            >
        </form>
    </div>
</template>
