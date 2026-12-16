<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { t } from '@/i18n/strings';
import { toUrl } from '@/lib/utils';
import { edit as editAppearance } from '@/routes/appearance';
import { usePage } from '@inertiajs/vue3';
import { index as apiTokens } from '@/routes/api-tokens';
import { edit as editNotifications } from '@/routes/notification-settings';
import { edit as editProfile } from '@/routes/profile';
import { edit as editSecurity } from '@/routes/security';
import { apps as connectedApps } from '@/routes/settings';
import type { NavItem } from '@/types';

const sidebarNavItems = computed<NavItem[]>(() => [
    {
        title: t('core:nav.settings_profile'),
        href: editProfile(),
    },
    {
        title: t('core:nav.settings_security'),
        href: editSecurity(),
    },
    {
        title: t('core:connected.title'),
        href: connectedApps(),
    },
    {
        title: t('core:nav.settings_notifications'),
        href: editNotifications(),
    },
    // Only for users who may create API tokens (S-0913).
    ...((usePage().props.auth.permissions ?? []).includes(
        'core.api_tokens.manage',
    )
        ? [{ title: t('core:nav.settings_api_tokens'), href: apiTokens() }]
        : []),
    {
        title: t('core:nav.settings_appearance'),
        href: editAppearance(),
    },
]);

const { isCurrentOrParentUrl } = useCurrentUrl();
</script>

<template>
    <div class="px-4 py-6">
        <Heading
            as="h2"
            :title="$t('core:settings.title')"
            :description="$t('core:settings.description')"
        />

        <!-- gap, not space-x: it stays between navigation and content in both directions (BL-026). -->
        <div class="flex flex-col lg:flex-row lg:gap-12">
            <aside class="w-full max-w-xl lg:w-48" data-test="settings-nav">
                <nav
                    class="flex flex-col gap-1"
                    :aria-label="$t('core:settings.title')"
                >
                    <Button
                        v-for="item in sidebarNavItems"
                        :key="toUrl(item.href)"
                        variant="ghost"
                        :class="[
                            'w-full justify-start',
                            { 'bg-muted': isCurrentOrParentUrl(item.href) },
                        ]"
                        as-child
                    >
                        <Link :href="item.href">
                            <component :is="item.icon" class="h-4 w-4" />
                            {{ item.title }}
                        </Link>
                    </Button>
                </nav>
            </aside>

            <Separator class="my-6 lg:hidden" />

            <div class="flex-1 md:max-w-2xl" data-test="settings-content">
                <section
                    class="max-w-2xl space-y-12 rounded-card border bg-card p-6"
                >
                    <slot />
                </section>
            </div>
        </div>
    </div>
</template>
