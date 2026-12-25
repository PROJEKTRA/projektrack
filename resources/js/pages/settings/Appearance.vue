<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppearanceController from '@/actions/App/Http/Controllers/Settings/AppearanceController';
import AppearanceTabs from '@/components/AppearanceTabs.vue';
import Heading from '@/components/Heading.vue';
import { t } from '@/i18n/strings';
import { edit } from '@/routes/appearance';

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('core:settings.appearance.title'),
                href: edit(),
            },
        ],
    }),
});

const compact = computed(() => Boolean(usePage().props.auth.user?.compact));

function choose(value: boolean): void {
    router.put(
        AppearanceController.update.url(),
        { compact: value },
        { preserveScroll: true },
    );
}
</script>

<template>
    <Head :title="$t('core:settings.appearance.title')" />

    <h1 class="sr-only">{{ $t('core:settings.appearance.title') }}</h1>

    <div class="space-y-6">
        <Heading
            variant="small"
            :title="$t('core:settings.appearance.title')"
            :description="$t('core:settings.appearance.description')"
        />
        <AppearanceTabs />
        <label class="flex items-start gap-3">
            <input
                type="checkbox"
                class="mt-0.5 size-4 shrink-0 accent-primary"
                :checked="compact"
                data-test="compact"
                @change="choose(($event.target as HTMLInputElement).checked)"
            />
            <span class="space-y-0.5">
                <span class="block text-sm font-medium">{{
                    $t('core:settings.appearance.compact')
                }}</span>
                <span class="block text-sm text-muted-foreground">{{
                    $t('core:settings.appearance.compact_help')
                }}</span>
            </span>
        </label>
    </div>
</template>
