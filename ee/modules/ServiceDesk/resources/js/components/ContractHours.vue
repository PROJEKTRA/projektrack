<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { formatDay } from '@/i18n/formats';
import { formatHours } from '@/lib/hours';
import type { ContractUse } from '../types';

/** What requests have used up of the hours planned for their contract (S-1908). Customers never read it. */
defineProps<{ hours: ContractUse }>();
</script>

<template>
    <section
        class="space-y-1 rounded-lg border p-4 text-sm"
        :aria-label="$t('servicedesk:contract_hours.title')"
        data-test="contract-hours"
    >
        <p v-if="hours.not_running">
            {{
                $t(`servicedesk:contract_hours.${hours.not_running.why}`, {
                    contract: hours.contract,
                    day: hours.not_running.on
                        ? formatDay(hours.not_running.on)
                        : '',
                })
            }}
        </p>
        <template v-else-if="hours.periods">
            <h2 class="font-medium">
                {{
                    $t('servicedesk:contract_hours.of', {
                        contract: hours.contract,
                    })
                }}
            </h2>
            <p
                v-for="p in hours.periods"
                :key="p.period"
                class="tabular-nums"
                :class="{ 'text-destructive': p.left_minutes <= 0 }"
            >
                {{ $t(`projects:quota.now_${p.period}`) }}:
                {{
                    $t(
                        p.left_minutes < 0
                            ? 'servicedesk:contract_hours.over'
                            : 'servicedesk:contract_hours.left',
                        {
                            used: formatHours(p.used_minutes),
                            planned: formatHours(p.minutes),
                            waiting: formatHours(p.waiting_minutes),
                            rest: formatHours(Math.abs(p.left_minutes)),
                        },
                    )
                }}
                <strong v-if="p.left_minutes <= 0">{{
                    $t('servicedesk:contract_hours.used_up')
                }}</strong>
                <span v-if="p.part" class="block text-muted-foreground">{{
                    $t('projects:quota.part')
                }}</span>
            </p>
            <p class="text-muted-foreground">
                {{ $t('servicedesk:contract_hours.hint') }}
            </p>
        </template>
        <p v-else>
            {{
                hours.ask
                    ? $t('servicedesk:contract_hours.ask', { names: hours.ask })
                    : $t('servicedesk:contract_hours.ask_lead')
            }}
        </p>
    </section>
</template>
