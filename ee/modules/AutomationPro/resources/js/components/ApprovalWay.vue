<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Badge } from '@/components/ui/badge';
import { formatDateTime } from '@/i18n/formats';
import type { ApprovalStep } from '../types';

/** All steps of an approval: who said what, who is asked now and who comes after. */
defineProps<{ steps: ApprovalStep[] }>();
</script>

<template>
    <ol class="divide-y rounded-lg border text-sm">
        <li
            v-for="(s, i) in steps"
            :key="i"
            class="space-y-2 p-4"
            :aria-current="s.state === 'now' ? 'step' : undefined"
            data-test="approval-step"
        >
            <p class="flex flex-wrap items-center gap-2">
                <span class="font-medium">
                    {{ $t('automation_pro:approvals.step', { n: i + 1 }) }}
                    <bdi v-if="s.name">{{ s.name }}</bdi>
                </span>
                <span v-if="s.customer" class="text-muted-foreground">{{
                    $t('automation_pro:asks.customer')
                }}</span>
                <Badge :variant="s.state === 'now' ? 'default' : 'secondary'">{{
                    $t(`automation_pro:state.${s.state}`)
                }}</Badge>
            </p>
            <p
                v-if="s.people.length > 1 && ['now', 'later'].includes(s.state)"
                class="text-muted-foreground"
            >
                {{ $t(`automation_pro:mode.${s.everybody ? 'all' : 'one'}`) }}
            </p>
            <ul class="space-y-1">
                <li v-for="(p, x) in s.people" :key="x">
                    <bdi>{{
                        p.by === null || s.customer
                            ? p.name
                            : $t('automation_pro:approvals.by_for', {
                                  by: p.by,
                                  name: p.name,
                              })
                    }}</bdi>
                    <template v-if="p.approved !== null">
                        <span class="text-muted-foreground">
                            ·
                            {{
                                $t(
                                    `automation_pro:status.${p.approved ? 'approved' : 'refused'}`,
                                )
                            }}<template v-if="s.customer && p.by">
                                ·
                                {{
                                    $t('automation_pro:approvals.typed', {
                                        name: p.by,
                                    })
                                }}</template
                            ><template v-if="p.at">
                                · {{ formatDateTime(p.at) }}</template
                            >
                        </span>
                        <p
                            v-if="p.comment"
                            dir="auto"
                            class="break-words whitespace-pre-wrap text-muted-foreground"
                        >
                            {{ p.comment }}
                        </p>
                    </template>
                    <span
                        v-else-if="s.state === 'now'"
                        class="text-muted-foreground"
                    >
                        · {{ $t('automation_pro:approvals.waits')
                        }}<template v-if="p.unsent"
                            >,
                            {{
                                $t('automation_pro:approvals.unsent')
                            }}</template
                        ></span
                    >
                </li>
            </ul>
        </li>
    </ol>
</template>
