<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { formatDateTime } from '@/i18n/formats';
import { formatHours } from '@/lib/hours';
import type { RequestClock } from '../types';

/** Within what time a request is answered and solved (S-1899). Customers never see it. */
defineProps<{ clock: RequestClock }>();
</script>

<template>
    <section
        class="space-y-2 rounded-lg border p-4 text-sm"
        data-test="clock"
        :aria-label="$t('servicedesk:clock.title')"
    >
        <dl class="flex flex-wrap gap-x-6 gap-y-2">
            <div v-for="c in clock.clocks" :key="c.kind">
                <dt class="text-muted-foreground">
                    {{ $t(`servicedesk:clock.${c.kind}`) }}
                </dt>
                <dd :data-test="`clock-${c.kind}`">
                    <template v-if="c.target_minutes === null">{{
                        $t('servicedesk:targets.none')
                    }}</template>
                    <template v-else>
                        <bdi>{{ formatHours(c.target_minutes) }}</bdi>
                        <template v-if="c.due_at">
                            ·
                            {{
                                $t('servicedesk:clock.due', {
                                    at: formatDateTime(c.due_at),
                                })
                            }}</template
                        >
                    </template>
                </dd>
            </div>
        </dl>
        <p class="text-muted-foreground" data-test="clock-from">
            {{
                $t(`servicedesk:clock.from.${clock.from}`, {
                    number: clock.contract ?? '',
                })
            }}
        </p>
    </section>
</template>
