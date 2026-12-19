<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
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
        <div
            class="flex max-w-2xl flex-col lg:max-w-none lg:flex-row lg:gap-12"
        >
            <!-- Below lg the entries are one row that scrolls sideways, not six rows one under the other. -->
            <aside
                class="mb-4 w-full lg:mb-0 lg:w-48 lg:shrink-0"
                data-test="settings-nav"
            >
                <nav
                    class="flex gap-1 overflow-x-auto scroll-shadow-x p-1 [--scroll-shadow-cover:var(--background)] lg:flex-col lg:overflow-visible lg:bg-none lg:p-0"
                    :aria-label="$t('core:settings.title')"
                >
                    <Button
                        v-for="item in sidebarNavItems"
                        :key="toUrl(item.href)"
                        variant="ghost"
                        :class="[
                            'shrink-0 justify-start lg:w-full',
                            { 'bg-muted': isCurrentOrParentUrl(item.href) },
                        ]"
                        as-child
                    >
                        <Link
                            :href="item.href"
                            :aria-current="
                                isCurrentOrParentUrl(item.href)
                                    ? 'page'
                                    : undefined
                            "
                        >
                            <component :is="item.icon" class="h-4 w-4" />
                            {{ item.title }}
                        </Link>
                    </Button>
                </nav>
            </aside>

            <div
                class="min-w-0 flex-1 lg:max-w-2xl"
                data-test="settings-content"
            >
                <section
                    class="max-w-2xl space-y-12 rounded-card border bg-card p-6"
                >
                    <slot />
                </section>
            </div>
        </div>
    </div>
</template>
