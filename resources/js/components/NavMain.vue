<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { ChevronRight } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import {
    SidebarGroup,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { activePath, groupNav, openGroups, toggleGroup } from '@/lib/nav';
import { keep, stored } from '@/lib/storage';
import { toUrl } from '@/lib/utils';
import type { NavItem } from '@/types';

const props = defineProps<{
    items: NavItem[];
}>();

const page = usePage();
const { currentUrl } = useCurrentUrl();
const { state, isMobile } = useSidebar();

// The current page: a thin accent line at its start and along its sub-menu, no filled block (S-1742).
const ENTRY =
    'relative pointer-coarse:h-10 data-[active=true]:bg-transparent data-[active=true]:hover:bg-sidebar-accent data-[active=true]:before:absolute data-[active=true]:before:inset-y-1.5 data-[active=true]:before:start-0 data-[active=true]:before:w-0.5 data-[active=true]:before:rounded-full data-[active=true]:before:bg-sidebar-ring';
const LINE =
    'relative before:absolute before:inset-y-0 before:start-0 before:w-px before:bg-sidebar-ring/50';

const path = (item: NavItem) => toUrl(item.href);

const groups = computed(() => groupNav(props.items));
const active = computed(() =>
    activePath(props.items.map(path), currentUrl.value),
);
const activeGroup = computed(
    () =>
        groups.value.find((group) =>
            group.items.some((item) => path(item) === active.value),
        )?.key ?? null,
);

// Remembered per person on this device.
const storageKey = `nav.open.${page.props.auth.user?.id ?? 0}`;
const open = ref(openGroups(stored(storageKey), activeGroup.value));

// Going to a page opens its area, so the current entry is always visible.
watch(activeGroup, (group) => {
    if (group && !open.value.includes(group)) {
        open.value = [...open.value, group];
    }
});

function toggle(key: string) {
    open.value = toggleGroup(open.value, key);
    keep(storageKey, JSON.stringify(open.value));
}

// The narrow icon bar has no room for area names: it shows every entry.
const iconsOnly = computed(
    () => state.value === 'collapsed' && !isMobile.value,
);
const expanded = (key: string | null) =>
    key === null || iconsOnly.value || open.value.includes(key);
const current = (key: string | null) =>
    key !== null && !iconsOnly.value && key === activeGroup.value;
</script>

<template>
    <SidebarGroup class="px-2 py-0">
        <template v-for="(group, index) in groups" :key="group.key ?? 'top'">
            <!-- The narrow bar has no area names: a line tells where an area ends (S-1716). -->
            <div
                v-if="iconsOnly && index > 0"
                class="mx-2 my-2 h-px bg-sidebar-border"
                role="separator"
                data-test="nav-divider"
            />
            <button
                v-if="group.key && !iconsOnly"
                type="button"
                class="mt-3 flex h-8 w-full shrink-0 items-center gap-2 rounded-md px-2 text-xs font-medium text-sidebar-foreground/70 ring-sidebar-ring outline-hidden hover:bg-sidebar-accent hover:text-sidebar-accent-foreground focus-visible:ring-2 pointer-coarse:h-10"
                :aria-expanded="expanded(group.key)"
                :aria-controls="`nav-group-${group.key}`"
                :data-test="`nav-group-${group.key}`"
                @click="toggle(group.key)"
            >
                <span class="truncate">{{
                    $t(`core:nav.group.${group.key}`)
                }}</span>
                <ChevronRight
                    class="ms-auto size-4 shrink-0 transition-transform"
                    :class="
                        expanded(group.key) ? 'rotate-90' : 'rtl:rotate-180'
                    "
                    aria-hidden="true"
                />
            </button>
            <SidebarMenu
                v-show="expanded(group.key)"
                :id="group.key ? `nav-group-${group.key}` : undefined"
                :class="current(group.key) ? LINE : undefined"
                :data-current="current(group.key) ? 'true' : undefined"
            >
                <SidebarMenuItem v-for="item in group.items" :key="item.title">
                    <SidebarMenuButton
                        as-child
                        :class="ENTRY"
                        :is-active="path(item) === active"
                        :tooltip="item.title"
                    >
                        <Link
                            :href="item.href"
                            :aria-current="
                                path(item) === active ? 'page' : undefined
                            "
                        >
                            <component :is="item.icon" />
                            <span>{{ item.title }}</span>
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </template>
    </SidebarGroup>
</template>
