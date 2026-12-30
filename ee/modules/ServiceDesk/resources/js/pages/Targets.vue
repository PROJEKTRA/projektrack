<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { ref } from 'vue';
import DeskController from '@/actions/Modules/ServiceDesk/Http/DeskController';
import TargetsController from '@/actions/Modules/ServiceDesk/Http/TargetsController';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';
import DeskTabs from '../components/DeskTabs.vue';
import HoursDialog from '../components/HoursDialog.vue';
import TargetsDialog from '../components/TargetsDialog.vue';
import type { ServiceHours, TargetSet } from '../types';

/** Hours of service, and targets by priority, customer and contract (S-1899). */
const props = defineProps<{
    hours: ServiceHours[];
    targets: TargetSet[];
    priorities: string[];
    /** The module with public holidays is on. */
    holidays: boolean;
    regions: { value: string; label: string }[];
    timezones: { value: string; label: string }[];
    timezone: string;
    companies: { id: string; name: string }[];
    contracts: { id: string; name: string }[];
    may: { settings: boolean; types: boolean; requests: boolean };
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('servicedesk:module_name'),
                href: DeskController.index(),
            },
            {
                title: t('servicedesk:targets.title'),
                href: TargetsController.index(),
            },
        ],
    }),
});

const hoursOpen = ref(false);
const setOpen = ref(false);
const oneHours = ref<ServiceHours | null>(null);
const oneSet = ref<TargetSet | null>(null);

function editHours(h: ServiceHours | null): void {
    oneHours.value = h;
    hoursOpen.value = true;
}

function editSet(s: TargetSet | null): void {
    oneSet.value = s;
    setOpen.value = true;
}

const day = (spans: { from: string; to: string }[]): string =>
    spans.map((s) => `${s.from}-${s.to}`).join(', ') ||
    t('servicedesk:hours.closed');
const time = (minutes: number | null | undefined): string =>
    minutes ? formatHours(minutes) : t('servicedesk:targets.none');
const nameOf = (s: TargetSet): string =>
    s.for === 'all'
        ? t('servicedesk:targets.for.all')
        : `${t(`servicedesk:targets.for.${s.for}`)}: ${s.name ?? ''}`;
const hoursOf = (s: TargetSet): string =>
    props.hours.find((h) => h.id === s.service_hours_id)?.name ?? '';
</script>

<template>
    <Head :title="$t('servicedesk:targets.title')" />

    <div class="space-y-8 px-4 py-6">
        <Heading
            :title="$t('servicedesk:targets.title')"
            :description="$t('servicedesk:targets.description')"
            about="target"
        />
        <DeskTabs
            current="targets"
            :requests="may.requests"
            :kinds="may.types"
            targets
            :settings="may.settings"
        />

        <section class="space-y-3" data-test="hours">
            <h2 class="font-medium">{{ $t('servicedesk:hours.title') }}</h2>
            <p v-if="!holidays" class="text-sm text-muted-foreground">
                {{ $t('servicedesk:hours.no_calendar') }}
            </p>
            <p v-if="hours.length === 0" class="text-sm">
                {{ $t('servicedesk:hours.empty') }}
            </p>
            <ul v-else class="divide-y rounded-lg border">
                <li
                    v-for="h in hours"
                    :key="h.id"
                    class="flex flex-wrap items-start justify-between gap-3 p-4"
                >
                    <div class="space-y-1 text-sm">
                        <p class="font-medium">
                            <bdi>{{ h.name }}</bdi>
                        </p>
                        <p class="text-muted-foreground">
                            <bdi>{{ h.timezone }}</bdi>
                        </p>
                        <dl class="grid grid-cols-[auto_1fr] gap-x-4">
                            <template v-for="(spans, i) in h.week" :key="i">
                                <dt>{{ $t(`servicedesk:day.${i + 1}`) }}</dt>
                                <dd>
                                    <bdi>{{ day(spans) }}</bdi>
                                </dd>
                            </template>
                        </dl>
                    </div>
                    <Button
                        size="sm"
                        variant="outline"
                        :aria-label="`${$t('servicedesk:hours.edit')}: ${h.name}`"
                        @click="editHours(h)"
                        >{{ $t('servicedesk:targets.change') }}</Button
                    >
                </li>
            </ul>
            <Button data-test="new-hours" @click="editHours(null)">{{
                $t('servicedesk:hours.add')
            }}</Button>
        </section>

        <section v-if="hours.length > 0" class="space-y-3" data-test="targets">
            <h2 class="font-medium">{{ $t('servicedesk:targets.list') }}</h2>
            <p class="text-sm text-muted-foreground">
                {{ $t('servicedesk:targets.order') }}
            </p>
            <p v-if="targets.length === 0" class="text-sm">
                {{ $t('servicedesk:targets.empty') }}
            </p>
            <div
                v-for="s in targets"
                :key="s.id"
                class="space-y-3 rounded-lg border p-4"
            >
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <h3 class="text-sm font-medium">
                        <bdi>{{ nameOf(s) }}</bdi>
                        <span class="font-normal text-muted-foreground">
                            · <bdi>{{ hoursOf(s) }}</bdi></span
                        >
                    </h3>
                    <Button
                        size="sm"
                        variant="outline"
                        :aria-label="`${$t('servicedesk:targets.edit')}: ${nameOf(s)}`"
                        @click="editSet(s)"
                        >{{ $t('servicedesk:targets.change') }}</Button
                    >
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full max-w-xl text-sm">
                        <thead>
                            <tr class="text-start text-muted-foreground">
                                <th class="py-1 text-start font-normal">
                                    {{ $t('servicedesk:field.priority') }}
                                </th>
                                <th
                                    v-for="k in ['reply', 'solve']"
                                    :key="k"
                                    class="py-1 text-end font-normal"
                                >
                                    {{ $t(`servicedesk:clock.${k}`) }}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="p in priorities" :key="p">
                                <th class="py-1 text-start font-normal">
                                    {{ $t(`work:priority.${p}`) }}
                                </th>
                                <td class="py-1 text-end tabular-nums">
                                    <bdi>{{ time(s.targets[p]?.reply) }}</bdi>
                                </td>
                                <td class="py-1 text-end tabular-nums">
                                    <bdi>{{ time(s.targets[p]?.solve) }}</bdi>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <Button data-test="new-targets" @click="editSet(null)">{{
                $t('servicedesk:targets.add')
            }}</Button>
        </section>
    </div>

    <HoursDialog
        v-model:open="hoursOpen"
        :hours="oneHours"
        :regions="regions"
        :timezones="timezones"
        :timezone="timezone"
    />
    <TargetsDialog
        v-model:open="setOpen"
        :set="oneSet"
        :hours="hours"
        :priorities="priorities"
        :companies="companies"
        :contracts="contracts"
    />
</template>
