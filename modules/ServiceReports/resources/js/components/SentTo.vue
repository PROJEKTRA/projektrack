<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { computed } from 'vue';
import { formatDate } from '@/i18n/formats';
import { t } from '@/i18n/strings';

/** When and to whom a report went by mail (S-1837). An address erased after a year is empty. */
export type Sent = {
    to: string;
    at: string;
    status: 'queued' | 'sent' | 'failed';
};
const props = defineProps<{ sent: Sent[] }>();

const lines = computed(() => {
    const groups = new Map<
        string,
        { status: Sent['status']; date: string; to: string[] }
    >();
    for (const s of props.sent) {
        const date = s.status === 'sent' ? formatDate(s.at) : '';
        const key = `${s.status} ${date}`;
        const group = groups.get(key) ?? { status: s.status, date, to: [] };
        if (s.to !== '') {
            group.to.push(s.to);
        }

        groups.set(key, group);
    }

    return [...groups.values()].map((g) => {
        const values = { date: g.date, addresses: g.to.join(', ') };

        return {
            failed: g.status === 'failed',
            text:
                g.status === 'sent'
                    ? t(
                          g.to.length > 0
                              ? 'service_reports:send.sent'
                              : 'service_reports:send.sent_erased',
                          values,
                      )
                    : t(
                          g.status === 'queued'
                              ? 'service_reports:send.waiting'
                              : 'service_reports:send.failed',
                          values,
                      ),
        };
    });
});
</script>

<template>
    <span
        v-for="line in lines"
        :key="line.text"
        class="block text-xs"
        :class="line.failed ? 'text-destructive' : 'text-muted-foreground'"
        data-test="sent-to"
        >{{ line.text }}</span
    >
</template>
