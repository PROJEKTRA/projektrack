<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import OfflineController from '@/actions/Modules/Timesheets/Http/OfflineController';
import { Button } from '@/components/ui/button';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';
import { drop, openOffline, refuse, waiting } from '@/lib/offline';
import { requestJson } from '@/lib/requestJson';

/** Time that waits on this device, sent as soon as there is a network (PRD-TIME-04). */
const emit = defineEmits<{ ready: [] }>();
const busy = ref(false);

async function send(): Promise<void> {
    if (busy.value || !navigator.onLine) {
        return;
    }

    busy.value = true;
    let booked = 0;

    for (const entry of [...waiting.value]) {
        const result = await requestJson<{ booked: boolean }>(
            'POST',
            OfflineController.store.url(),
            entry,
        );

        if (result.ok) {
            drop(entry.key);
            booked++;
        } else if (result.message) {
            refuse(entry.key, result.message);
        } else {
            // No network, or signed out: everything stays.
            break;
        }
    }

    busy.value = false;

    if (booked > 0) {
        router.reload();
    }
}

const again = () => void send();

onMounted(async () => {
    await openOffline(usePage().props.auth.user.id);
    emit('ready');
    window.addEventListener('online', again);
    await send();
});
onBeforeUnmount(() => window.removeEventListener('online', again));

function remove(key: string): void {
    if (confirm(t('timesheets:offline.remove_confirm'))) {
        drop(key);
    }
}

defineExpose({ send });
</script>

<template>
    <section
        v-if="waiting.length > 0"
        class="space-y-3 rounded-lg border border-warning p-4"
        data-test="offline-waiting"
    >
        <div class="flex flex-wrap items-center justify-between gap-2">
            <p role="status">
                {{
                    $t('timesheets:offline.waiting', { count: waiting.length })
                }}
            </p>
            <Button size="sm" :disabled="busy" @click="send">{{
                $t('timesheets:offline.send')
            }}</Button>
        </div>
        <ul class="divide-y text-sm">
            <li
                v-for="e in waiting"
                :key="e.key"
                class="flex flex-wrap items-center justify-between gap-2 py-2"
            >
                <div class="min-w-0">
                    <bdi>{{ formatDay(e.date) }}</bdi>,
                    <bdi>{{ formatHours(e.minutes) }}</bdi>,
                    <bdi>{{ e.name }}</bdi>
                    <p v-if="e.description" class="text-muted-foreground">
                        <bdi>{{ e.description }}</bdi>
                    </p>
                    <p v-if="e.error" class="text-destructive" role="alert">
                        {{ e.error }}
                    </p>
                </div>
                <Button size="sm" variant="ghost" @click="remove(e.key)">{{
                    $t('timesheets:offline.remove')
                }}</Button>
            </li>
        </ul>
    </section>
</template>
