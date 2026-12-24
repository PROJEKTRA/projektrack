<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import OfflineController from '@/actions/Modules/Timesheets/Http/OfflineController';
import TimesheetController from '@/actions/Modules/Timesheets/Http/TimesheetController';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import { parseHours } from '@/lib/hours';
import {
    capture,
    forgetOffline,
    keepPage,
    offlinePerson,
    offlinePossible,
    switchOn,
    waiting,
} from '@/lib/offline';
import OfflineTime from '../components/OfflineTime.vue';
import { booked } from '../rows';

/*
 * PRD-TIME-04: time on the way, without a network. This page is kept on the
 * device once the person switched it on there.
 */
/** A package stands once, or once for each job of the person: the value is a row of the timesheet. */
const props = defineProps<{ packages: { value: string; text: string }[] }>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('timesheets:title'), href: TimesheetController.index() },
            {
                title: t('timesheets:offline.title'),
                href: OfflineController.page(),
            },
        ],
    }),
});

const on = ref(false);
const possible = ref(true);
const online = ref(true);
const failed = ref(false);
const busy = ref(false);
const list = ref<InstanceType<typeof OfflineTime> | null>(null);

function localDay(): string {
    const now = new Date();

    return [now.getFullYear(), now.getMonth() + 1, now.getDate()]
        .map((n) => String(n).padStart(2, '0'))
        .join('-');
}

const pack = ref('');
const date = ref(localDay());
const hours = ref('');
const note = ref('');
const errors = ref<Record<string, string | undefined>>({});
const options = computed(() => [{ value: '', text: '-' }, ...props.packages]);

const network = () => {
    online.value = navigator.onLine;
};

onMounted(() => {
    possible.value = offlinePossible();
    network();
    window.addEventListener('online', network);
    window.addEventListener('offline', network);
});
onBeforeUnmount(() => {
    window.removeEventListener('online', network);
    window.removeEventListener('offline', network);
});

function ready(): void {
    on.value = offlinePerson() !== null;

    // New projects and a new version of the program reach the kept page here.
    if (on.value && navigator.onLine && offlinePossible()) {
        void keepPage();
    }
}

async function start(): Promise<void> {
    busy.value = true;
    failed.value = false;

    try {
        await switchOn(usePage().props.auth.user.id);
        on.value = true;
    } catch {
        failed.value = true;
    }

    busy.value = false;
}

async function stop(): Promise<void> {
    if (
        waiting.value.length > 0 &&
        !confirm(t('core:offline.lost', { count: waiting.value.length }))
    ) {
        return;
    }

    await forgetOffline();
    on.value = false;
}

function add(): void {
    const minutes = parseHours(hours.value);
    errors.value = {
        pack: pack.value === '' ? t('timesheets:offline.pick') : undefined,
        date: /^\d{4}-\d{2}-\d{2}$/.test(date.value)
            ? undefined
            : t('timesheets:offline.no_date'),
        hours:
            minutes === null || minutes < 1 || minutes > 1560
                ? t('timesheets:invalid')
                : undefined,
    };

    if (minutes === null || Object.values(errors.value).some(Boolean)) {
        return;
    }

    capture({
        ...booked(pack.value),
        name: props.packages.find((p) => p.value === pack.value)?.text ?? '',
        date: date.value,
        minutes,
        description: note.value.trim(),
    });
    hours.value = '';
    note.value = '';
    void list.value?.send();
}
</script>

<template>
    <Head :title="$t('timesheets:offline.title')">
        <link
            rel="manifest"
            crossorigin="use-credentials"
            :href="OfflineController.manifest.url()"
        />
    </Head>

    <div class="max-w-2xl space-y-6 px-4 py-6">
        <Heading
            :title="$t('timesheets:offline.title')"
            :description="$t('timesheets:offline.description')"
        />
        <p v-if="!online" role="status" data-test="no-network">
            {{ $t('timesheets:offline.no_network') }}
        </p>

        <OfflineTime ref="list" @ready="ready" />

        <form
            v-if="on"
            class="grid gap-4 rounded-lg border p-4 sm:grid-cols-2"
            @submit.prevent="add"
        >
            <SelectField
                v-model="pack"
                class="sm:col-span-2"
                name="pack"
                :label="$t('timesheets:offline.package')"
                :options="options"
                :errors="errors"
            />
            <TextField
                v-model="date"
                name="date"
                type="date"
                :label="$t('timesheets:offline.date')"
                :errors="errors"
                required
            />
            <TextField
                v-model="hours"
                name="hours"
                :label="$t('timesheets:offline.hours')"
                :errors="errors"
                required
                autocomplete="off"
            />
            <TextField
                v-model="note"
                class="sm:col-span-2"
                name="note"
                :label="$t('timesheets:offline.note')"
                :errors="errors"
                :maxlength="500"
            />
            <div class="sm:col-span-2">
                <Button type="submit" data-test="offline-add">{{
                    $t('timesheets:offline.add')
                }}</Button>
            </div>
        </form>

        <section class="space-y-3 rounded-lg border p-4">
            <p class="text-sm text-muted-foreground">
                {{ $t('timesheets:offline.device_hint') }}
            </p>
            <p v-if="!possible" role="note">
                {{ $t('timesheets:offline.not_possible') }}
            </p>
            <p v-if="failed" class="text-destructive" role="alert">
                {{ $t('timesheets:offline.failed') }}
            </p>
            <Button
                v-if="!on"
                :disabled="!possible || busy"
                data-test="offline-on"
                @click="start"
                >{{ $t('timesheets:offline.on') }}</Button
            >
            <Button v-else variant="secondary" @click="stop">{{
                $t('timesheets:offline.off')
            }}</Button>
        </section>
    </div>
</template>
