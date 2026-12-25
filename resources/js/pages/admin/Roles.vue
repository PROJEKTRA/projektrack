<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Check, ChevronRight, ShieldCheck } from '@lucide/vue';
import { computed, ref } from 'vue';
import RoleController from '@/actions/App/Http/Controllers/Admin/RoleController';
import Heading from '@/components/Heading.vue';
import ScrollCue from '@/components/ScrollCue.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import type { RightGroup, RoleRow } from '@/lib/rights';

const props = defineProps<{
    roles: RoleRow[];
    projectRoles: RoleRow[];
    groups: RightGroup[];
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('core:roles_page.title'),
                href: RoleController.index(),
            },
        ],
    }),
});

const matrix = ref(false);
// People at clients have no rights inside the company: no column for them.
const columns = computed(() =>
    [...props.roles.filter((r) => !r.portal), ...props.projectRoles].map(
        (r) => ({ ...r, held: new Set(r.rights) }),
    ),
);
const sections = computed(() => [
    { key: 'company', title: null, help: null, roles: props.roles },
    {
        key: 'projects',
        title: t('core:roles_page.in_projects'),
        help: t('core:roles_page.in_projects_help'),
        roles: props.projectRoles,
    },
]);
</script>

<template>
    <Head :title="$t('core:roles_page.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('core:roles_page.title')"
            :description="$t('core:roles_page.description')"
        />
        <div class="flex flex-wrap gap-2">
            <Button
                :variant="matrix ? 'outline' : 'default'"
                :aria-pressed="!matrix"
                @click="matrix = false"
                >{{ $t('core:roles_page.tab_roles') }}</Button
            >
            <Button
                :variant="matrix ? 'default' : 'outline'"
                :aria-pressed="matrix"
                data-test="matrix"
                @click="matrix = true"
                >{{ $t('core:roles_page.tab_matrix') }}</Button
            >
        </div>

        <template v-if="!matrix">
            <section
                v-for="section in sections"
                :key="section.key"
                class="space-y-3"
            >
                <Heading
                    v-if="section.title"
                    variant="small"
                    :title="section.title"
                    :description="section.help ?? undefined"
                />
                <ul class="divide-y rounded-lg border">
                    <li v-for="role in section.roles" :key="role.id">
                        <Link
                            :href="RoleController.show(role.id)"
                            class="flex items-center gap-4 px-4 py-3 ring-ring outline-hidden hover:bg-muted/50 focus-visible:ring-2 focus-visible:ring-inset"
                            data-test="role"
                        >
                            <span class="min-w-0 flex-1 space-y-1">
                                <span class="flex flex-wrap items-center gap-2">
                                    <bdi class="font-medium">{{
                                        role.name
                                    }}</bdi>
                                    <Badge
                                        v-if="role.own"
                                        variant="secondary"
                                        >{{ $t('core:roles_page.own') }}</Badge
                                    >
                                    <Badge
                                        v-if="role.two_factor"
                                        variant="outline"
                                        ><ShieldCheck aria-hidden="true" />{{
                                            $t('core:roles_page.second_factor')
                                        }}</Badge
                                    >
                                    <Badge
                                        v-if="!role.portal && !role.project"
                                        variant="outline"
                                        >{{
                                            $t(
                                                role.full
                                                    ? 'core:roles_page.full'
                                                    : 'core:roles_page.light',
                                            )
                                        }}</Badge
                                    >
                                </span>
                                <bdi
                                    v-if="role.description"
                                    class="block text-sm text-muted-foreground"
                                    >{{ role.description }}</bdi
                                >
                            </span>
                            <span
                                v-if="!role.project"
                                class="text-sm whitespace-nowrap text-muted-foreground"
                                >{{
                                    $t('core:roles_page.people', {
                                        count: role.people,
                                    })
                                }}</span
                            >
                            <ChevronRight
                                class="size-4 shrink-0 text-muted-foreground"
                                aria-hidden="true"
                            />
                        </Link>
                    </li>
                </ul>
            </section>
        </template>

        <ScrollCue v-else>
            <table class="w-full text-sm" data-test="roles-matrix">
                <thead class="text-muted-foreground">
                    <tr>
                        <th
                            scope="col"
                            class="sticky start-0 z-10 min-w-56 bg-card px-4 py-2 text-start font-medium"
                        >
                            {{ $t('core:roles_page.right') }}
                        </th>
                        <th
                            v-for="role in columns"
                            :key="role.id"
                            scope="col"
                            class="min-w-28 px-3 py-2 align-bottom font-medium"
                        >
                            <Link
                                :href="RoleController.show(role.id)"
                                class="underline underline-offset-4"
                                ><bdi>{{ role.name }}</bdi></Link
                            >
                            <span
                                v-if="role.project"
                                class="block text-xs font-normal"
                                >{{ $t('core:roles_page.in_projects') }}</span
                            >
                        </th>
                    </tr>
                </thead>
                <tbody v-for="group in groups" :key="group.key">
                    <tr class="border-t bg-muted">
                        <th
                            scope="rowgroup"
                            class="sticky start-0 bg-muted px-4 py-2 text-start font-medium"
                        >
                            {{ group.name }}
                        </th>
                        <!-- The names again: the head of a long table is out of sight. -->
                        <td
                            v-for="role in columns"
                            :key="role.id"
                            class="px-3 py-2 text-center text-xs text-muted-foreground"
                            aria-hidden="true"
                        >
                            <bdi>{{ role.name }}</bdi>
                        </td>
                    </tr>
                    <tr
                        v-for="right in group.rights"
                        :key="right.key"
                        class="border-t"
                    >
                        <th
                            scope="row"
                            class="sticky start-0 bg-card px-4 py-2 text-start font-normal"
                        >
                            {{ right.name }}
                        </th>
                        <td
                            v-for="role in columns"
                            :key="role.id"
                            class="px-3 py-2 text-center"
                        >
                            <template v-if="role.held.has(right.key)">
                                <Check
                                    class="inline size-4"
                                    aria-hidden="true"
                                /><span class="sr-only">{{
                                    $t('core:roles_page.has')
                                }}</span>
                            </template>
                            <span v-else class="sr-only">{{
                                $t('core:roles_page.has_not')
                            }}</span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </ScrollCue>
    </div>
</template>
