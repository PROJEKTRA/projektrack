<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { formatHours } from '@/lib/hours';
import type { RequestClocks } from '../types';
import ClockState from './ClockState.vue';

/** Within what time a request is answered and solved, and how far that is (S-1899, S-1900). Customers never see it. */
defineProps<{ clocks: RequestClocks }>();
</script>

<template>
    <section
        class="space-y-2 rounded-lg border p-4 text-sm"
        data-test="clock"
        :aria-label="$t('servicedesk:clock.title')"
    >
        <dl class="flex flex-wrap gap-x-8 gap-y-3">
            <div v-for="c in clocks.clocks" :key="c.kind">
                <dt class="text-muted-foreground">
                    {{ $t(`servicedesk:clock.${c.kind}`) }}
                </dt>
                <dd :data-test="`clock-${c.kind}`">
                    <template v-if="c.target_minutes === null">{{
                        $t('servicedesk:targets.none')
                    }}</template>
                    <template v-else>
                        <span v-if="c.state === 'ended' && !c.missed_at">{{
                            $t(
                                c.kind === 'reply' && !clocks.replied
                                    ? 'servicedesk:clock.no_reply'
                                    : 'servicedesk:clock.met',
                            )
                        }}</span>
                        <ClockState v-else :clock="c" />
                        <!-- Missed says it all when the time was just used up; more than it is named. -->
                        <span
                            v-if="
                                !c.missed_at ||
                                c.used_minutes !== c.target_minutes
                            "
                            class="block text-muted-foreground"
                            >{{
                                c.missed_at && c.used_minutes > c.target_minutes
                                    ? $t('servicedesk:clock.over', {
                                          over: formatHours(
                                              c.used_minutes - c.target_minutes,
                                          ),
                                          target: formatHours(c.target_minutes),
                                      })
                                    : $t('servicedesk:clock.used', {
                                          used: formatHours(c.used_minutes),
                                          target: formatHours(c.target_minutes),
                                      })
                            }}</span
                        >
                    </template>
                </dd>
            </div>
        </dl>
        <p class="text-muted-foreground" data-test="clock-from">
            {{
                $t(`servicedesk:clock.from.${clocks.from}`, {
                    number: clocks.contract ?? '',
                })
            }}
        </p>
    </section>
</template>
