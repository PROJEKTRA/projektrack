<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import type { HealthReason } from '../types';

/** Why a project is not green, and which rules could not be counted (S-1921). */
defineProps<{ reasons: HealthReason[]; unknown?: string[] }>();
</script>

<template>
    <ul
        v-if="reasons.length > 0 || unknown?.length"
        class="space-y-0.5 text-xs text-muted-foreground"
        data-test="health-reasons"
    >
        <li v-for="(reason, i) in reasons" :key="i">
            {{
                $t(`projects:health_reason.${reason.rule ?? 'hidden'}`, {
                    percent: reason.percent ?? 0,
                    days: reason.days ?? 0,
                    name: reason.name ?? '',
                })
            }}
        </li>
        <li v-for="rule in unknown" :key="rule">
            {{
                $t('projects:health_reason.unknown', {
                    rule: $t(`projects:health_rules.rule.${rule}`),
                })
            }}
        </li>
    </ul>
</template>
