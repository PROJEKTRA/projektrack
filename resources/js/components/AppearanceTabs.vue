<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Monitor, Moon, Sun } from '@lucide/vue';
import { computed } from 'vue';
import { useAppearance } from '@/composables/useAppearance';
import { t } from '@/i18n/strings';

const { appearance, updateAppearance } = useAppearance();

const tabs = computed(
    () =>
        [
            {
                value: 'light',
                Icon: Sun,
                label: t('core:settings.appearance.theme_light'),
            },
            {
                value: 'dark',
                Icon: Moon,
                label: t('core:settings.appearance.theme_dark'),
            },
            {
                value: 'system',
                Icon: Monitor,
                label: t('core:settings.appearance.theme_system'),
            },
        ] as const,
);
</script>

<template>
    <div class="grid w-full grid-cols-3 gap-1 rounded-lg bg-muted p-1">
        <button
            v-for="{ value, Icon, label } in tabs"
            :key="value"
            type="button"
            :aria-pressed="appearance === value"
            :class="[
                'flex min-w-0 items-center justify-center rounded-md px-3 py-1.5 transition-colors pointer-coarse:min-h-10',
                appearance === value
                    ? 'bg-card text-card-foreground shadow-xs ring-1 ring-line-strong'
                    : 'text-muted-foreground hover:bg-accent hover:text-accent-foreground',
            ]"
            @click="updateAppearance(value)"
        >
            <component :is="Icon" class="size-4 shrink-0" />
            <span class="ms-1.5 truncate text-sm">{{ label }}</span>
        </button>
    </div>
</template>
