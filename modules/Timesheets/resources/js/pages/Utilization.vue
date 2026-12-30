<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import PrivacyController from '@/actions/Modules/Timesheets/Http/PrivacyController';
import UtilizationController from '@/actions/Modules/Timesheets/Http/UtilizationController';
import Heading from '@/components/Heading.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDay, formatPlain } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';
import TimesheetTabs from '../components/TimesheetTabs.vue';

/** S-1919: how much of the own available time was booked, and how much went to customers. */
const props = defineProps<{
    from: string;
    to: string;
    share: {
        /** Null when nobody keeps absences and working times. */
        available_minutes: number | null;
        assumed: boolean;
        booked_minutes: number;
        customer_minutes: number;
        open_minutes: number;
        booked_percent: number | null;
        utilization_percent: number | null;
    };
    periods: { key: string; from: string; to: string }[];
    /** Somebody else, where the company shows single people (S-2037); null for oneself. */
    person?: { id: string; name: string } | null;
    /** Who looked at the own figures. */
    looks?: { name: string; count: number; day: string }[];
    /** Whether there is a page of teams for this person. */
    teams?: boolean;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('timesheets:utilization.title'),
                href: UtilizationController.index(),
            },
        ],
    }),
});

const form = useForm({
    from: props.from,
    to: props.to,
    ...(props.person ? { user_id: props.person.id } : {}),
});

const hours = (minutes: number | null) =>
    minutes === null
        ? t('timesheets:utilization.not_known')
        : formatHours(minutes);
const percent = (value: number | null) =>
    value === null
        ? t('timesheets:utilization.not_known')
        : t('timesheets:utilization.percent', { percent: formatPlain(value) });

const lines = computed(() => [
    { key: 'available', value: hours(props.share.available_minutes) },
    { key: 'booked', value: hours(props.share.booked_minutes) },
    { key: 'customer', value: hours(props.share.customer_minutes) },
    { key: 'open', value: hours(props.share.open_minutes) },
    { key: 'booked_percent', value: percent(props.share.booked_percent) },
    { key: 'share', value: percent(props.share.utilization_percent) },
]);

function show(): void {
    form.get(UtilizationController.index.url(), { preserveState: true });
}
</script>

<template>
    <Head :title="$t('timesheets:utilization.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('timesheets:utilization.title')"
            :description="
                $t(
                    person
                        ? 'timesheets:utilization.description_other'
                        : 'timesheets:utilization.description',
                )
            "
        />
        <TimesheetTabs current="utilization" />
        <p v-if="person" class="font-medium" data-test="person">
            {{ $t('timesheets:utilization.of') }} <bdi>{{ person.name }}</bdi>
        </p>
        <div class="flex flex-wrap gap-2">
            <Button v-if="teams" as-child size="sm" variant="outline"
                ><Link
                    :href="UtilizationController.teams()"
                    data-test="teams"
                    >{{ $t('timesheets:teams.title') }}</Link
                ></Button
            >
            <Button as-child size="sm" variant="outline"
                ><Link :href="PrivacyController.index()" data-test="privacy">{{
                    $t('timesheets:privacy.title')
                }}</Link></Button
            >
        </div>

        <nav
            class="flex flex-wrap gap-2"
            :aria-label="$t('timesheets:utilization.periods')"
        >
            <Button
                v-for="p in periods"
                :key="p.key"
                as-child
                size="sm"
                :variant="
                    p.from === from && p.to === to ? 'default' : 'outline'
                "
                ><Link
                    :href="
                        UtilizationController.index({
                            query: {
                                from: p.from,
                                to: p.to,
                                ...(person ? { user_id: person.id } : {}),
                            },
                        })
                    "
                    :aria-current="
                        p.from === from && p.to === to ? 'true' : undefined
                    "
                    :data-test="`period-${p.key}`"
                    >{{ $t(`timesheets:utilization.period.${p.key}`) }}</Link
                ></Button
            >
        </nav>
        <form class="flex flex-wrap items-end gap-3" @submit.prevent="show">
            <TextField
                v-model="form.from"
                name="from"
                type="date"
                :label="$t('core:list.from')"
                :errors="form.errors"
            />
            <TextField
                v-model="form.to"
                name="to"
                type="date"
                :label="$t('core:list.to')"
                :errors="form.errors"
            />
            <Button
                type="submit"
                variant="outline"
                :disabled="form.processing"
                data-test="show-days"
                >{{ $t('timesheets:utilization.show') }}</Button
            >
        </form>

        <dl class="max-w-xl space-y-2 rounded-lg border p-4 text-sm">
            <div
                v-for="line in lines"
                :key="line.key"
                class="flex flex-wrap justify-between gap-x-3"
                :data-test="`utilization-${line.key}`"
            >
                <dt class="text-muted-foreground">
                    {{ $t(`timesheets:utilization.${line.key}`) }}
                </dt>
                <dd class="font-medium tabular-nums">
                    <bdi>{{ line.value }}</bdi>
                </dd>
            </div>
        </dl>
        <p
            v-if="share.available_minutes === null"
            class="text-sm text-muted-foreground"
            data-test="no-absences"
        >
            {{ $t('timesheets:utilization.no_absences') }}
        </p>
        <p
            v-else-if="share.available_minutes === 0"
            class="text-sm text-muted-foreground"
            data-test="nothing-available"
        >
            {{ $t('timesheets:utilization.nothing_available') }}
        </p>
        <p
            v-if="share.assumed"
            class="text-sm text-muted-foreground"
            data-test="assumed"
        >
            {{ $t('timesheets:utilization.assumed') }}
        </p>
        <p class="text-sm text-muted-foreground">
            {{ $t('timesheets:utilization.how') }}
        </p>
        <section v-if="looks?.length" class="space-y-2" data-test="looks">
            <h2 class="font-medium">
                {{ $t('timesheets:utilization.looks') }}
            </h2>
            <ul class="text-sm">
                <li v-for="(look, i) in looks" :key="i">
                    <bdi>{{ look.name }}</bdi>:
                    {{
                        $t('timesheets:utilization.look', {
                            count: look.count,
                            day: formatDay(look.day),
                        })
                    }}
                </li>
            </ul>
        </section>
    </div>
</template>
