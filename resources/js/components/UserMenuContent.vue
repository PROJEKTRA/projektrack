<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { ExternalLink, Info, LogOut, Settings } from '@lucide/vue';
import {
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
} from '@/components/ui/dropdown-menu';
import UserInfo from '@/components/UserInfo.vue';
import { t } from '@/i18n/strings';
import { forgetAssistant } from '@/lib/assistant';
import { legalLinks } from '@/lib/legalLinks';
import { forgetOffline, offlinePerson, waitingCount } from '@/lib/offline';
import { logout } from '@/routes';
import { edit } from '@/routes/profile';
import type { User } from '@/types';

type Props = {
    user: User;
};

const handleLogout = () => {
    router.flushAll();
    forgetAssistant();
};

/** Nothing of the person stays on the device (PRD-TIME-04). */
const mayLeave = (): boolean => {
    const count = waitingCount();

    if (count > 0 && !confirm(t('core:offline.lost', { count }))) {
        return false;
    }

    if (offlinePerson() !== null) {
        void forgetOffline();
    }

    return true;
};

defineProps<Props>();
</script>

<template>
    <DropdownMenuLabel class="p-0 font-normal">
        <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
            <UserInfo :user="user" :show-email="true" />
        </div>
    </DropdownMenuLabel>
    <DropdownMenuSeparator />
    <DropdownMenuGroup>
        <DropdownMenuItem :as-child="true">
            <Link class="block w-full cursor-pointer" :href="edit()" prefetch>
                <Settings class="me-2 h-4 w-4" />
                {{ $t('core:nav.settings') }}
            </Link>
        </DropdownMenuItem>
        <DropdownMenuItem :as-child="true">
            <Link class="block w-full cursor-pointer" href="/about">
                <Info class="me-2 h-4 w-4" />
                {{ $t('core:nav.about') }}
            </Link>
        </DropdownMenuItem>
        <!-- The company's own addresses (S-1884). -->
        <DropdownMenuItem
            v-for="link in legalLinks($page.props.brand?.links)"
            :key="link.label"
            :as-child="true"
        >
            <a
                class="block w-full cursor-pointer"
                :href="link.href"
                target="_blank"
                rel="noopener noreferrer"
            >
                <ExternalLink class="me-2 h-4 w-4" />
                {{ $t(link.label) }}
            </a>
        </DropdownMenuItem>
    </DropdownMenuGroup>
    <DropdownMenuSeparator />
    <DropdownMenuItem :as-child="true">
        <Link
            class="block w-full cursor-pointer"
            :href="logout()"
            as="button"
            data-test="logout-button"
            :on-before="mayLeave"
            @click="handleLogout"
        >
            <LogOut class="me-2 h-4 w-4" />
            {{ $t('core:nav.log_out') }}
        </Link>
    </DropdownMenuItem>
</template>
