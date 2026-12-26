<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { formatDay } from '@/i18n/formats';
import type { Conflict } from '../types';

defineProps<{ conflicts: Conflict[] }>();
</script>

<template>
    <ul class="space-y-1 text-sm" data-test="conflicts">
        <li v-for="(c, i) in conflicts" :key="i">
            {{ $t(`absences:conflict.${c.kind}`) }}
            <bdi class="font-medium">{{ c.name }}</bdi><template
                v-if="c.project"
                >, <bdi>{{ c.project }}</bdi></template
            >,
            <bdi>{{
                c.from === c.to
                    ? formatDay(c.from)
                    : `${formatDay(c.from)} - ${formatDay(c.to)}`
            }}</bdi><template v-if="c.from_time"
                >, <bdi>{{ `${c.from_time}-${c.to_time}` }}</bdi></template
            >
            <template v-if="c.waiting">
                ({{ $t('absences:conflict.waiting') }})
            </template>
        </li>
    </ul>
</template>
