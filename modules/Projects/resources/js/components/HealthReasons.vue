<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { t } from '@/i18n/strings';
import type { HealthReason } from '../types';

/** Why a project is not green, and which rules could not be counted (S-1921). */
defineProps<{ reasons: HealthReason[]; unknown?: string[] }>();

function text(reason: HealthReason): string {
    const said = t(
        `projects:health_reason.${reason.rule ?? 'hidden'}${reason.at_least ? '_at_least' : ''}`,
        {
            percent: reason.percent ?? 0,
            days: reason.days ?? 0,
            name: reason.name ?? '',
        },
    );

    // A rounded percent alone does not say on which side of the limit it is.
    return reason.side
        ? t('projects:health_reason.with_limit', {
              reason: said,
              limit: t(`projects:health_reason.${reason.side}`, {
                  percent: reason.limit ?? 0,
              }),
          })
        : said;
}
</script>

<template>
    <ul
        v-if="reasons.length > 0 || unknown?.length"
        class="space-y-0.5 text-xs text-muted-foreground"
        data-test="health-reasons"
    >
        <li v-for="(reason, i) in reasons" :key="i">
            {{ text(reason) }}
        </li>
        <li v-for="rule in unknown" :key="rule">
            {{
                rule === 'no_income'
                    ? $t('projects:health_reason.no_income')
                    : $t('projects:health_reason.unknown', {
                          rule: $t(`projects:health_rules.rule.${rule}`),
                      })
            }}
        </li>
    </ul>
</template>
