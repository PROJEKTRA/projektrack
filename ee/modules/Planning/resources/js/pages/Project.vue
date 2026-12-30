<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AllocationController from '@/actions/Modules/Planning/Http/AllocationController';
import CapacityController from '@/actions/Modules/Planning/Http/CapacityController';
import ProjectController from '@/actions/Modules/Projects/Http/ProjectController';
import EmptyState from '@/components/EmptyState.vue';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';
import AllocationDialog from '../components/AllocationDialog.vue';
import type { Allocation, Member, Package } from '../types';

/** S-1926: who works how much on the work packages of a project, and when. */
const props = defineProps<{
    project: { id: string; number: string; name: string };
    allocations: Allocation[];
    more: boolean;
    past: boolean;
    packages: Package[];
    members: Member[];
    /** Hours are deleted in a closed project as well. */
    can: { plan: boolean; delete: boolean; members: boolean };
    today: string;
}>();

defineOptions({
    layout: (page: {
        project: { id: string; number: string; name: string };
    }) => ({
        breadcrumbs: [
            { title: t('projects:title'), href: ProjectController.index() },
            {
                title: `${page.project.number} ${page.project.name}`,
                href: ProjectController.show(page.project.id),
            },
            {
                title: t('planning:plan.title'),
                href: AllocationController.show(page.project.id),
            },
        ],
    }),
});

const editing = ref(false);
const current = ref<Allocation | null>(null);
const on = ref<string | null>(null);
const removing = ref<Allocation | null>(null);
const deleting = ref(false);

const groups = computed(() =>
    props.packages
        .map((p) => ({
            package: p,
            rows: props.allocations.filter((a) => a.work_package.id === p.id),
        }))
        .filter((g) => g.rows.length > 0),
);
const over = (p: Package) =>
    p.planned_minutes === null
        ? 0
        : Math.max(0, p.allocated_minutes - p.planned_minutes);
const mayAdd = computed(
    () => props.can.plan && props.packages.some((p) => p.open),
);

function edit(allocation: Allocation | null, packageId: string | null): void {
    current.value = allocation;
    on.value = packageId;
    editing.value = true;
}

function remove(): void {
    if (!removing.value) {
        return;
    }

    router.delete(AllocationController.destroy.url(removing.value.id), {
        preserveScroll: true,
        onStart: () => (deleting.value = true),
        onFinish: () => (deleting.value = false),
        onSuccess: () => (removing.value = null),
    });
}

const hours = (a: Allocation) =>
    a.minutes_per_week === null
        ? formatHours(a.minutes)
        : t('planning:plan.each_week', {
              hours: formatHours(a.minutes_per_week),
              all: formatHours(a.minutes),
          });
</script>

<template>
    <Head :title="$t('planning:plan.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('planning:plan.title')"
            :description="$t('planning:plan.description')"
            about="planned"
        />
        <div class="flex flex-wrap gap-2">
            <Button
                v-if="mayAdd"
                size="sm"
                data-test="new-allocation"
                @click="edit(null, null)"
                >{{ $t('planning:plan.new') }}</Button
            >
            <Button as-child size="sm" variant="outline"
                ><Link
                    :href="
                        CapacityController.index({
                            query: { project: project.id },
                        })
                    "
                    data-test="to-capacity"
                    >{{ $t('planning:plan.to_capacity') }}</Link
                ></Button
            >
            <Button as-child size="sm" variant="outline"
                ><Link
                    :href="
                        AllocationController.show(project.id, {
                            query: past ? {} : { past: 1 },
                        })
                    "
                    data-test="past"
                    >{{
                        $t(
                            past
                                ? 'planning:plan.without_past'
                                : 'planning:plan.with_past',
                        )
                    }}</Link
                ></Button
            >
        </div>

        <EmptyState
            v-if="groups.length === 0"
            :title="$t('planning:plan.empty')"
            :description="
                $t(
                    packages.length === 0
                        ? 'planning:plan.no_packages'
                        : 'planning:plan.empty_how',
                )
            "
        />
        <p v-if="more" class="text-sm">{{ $t('planning:plan.more') }}</p>

        <section
            v-for="group in groups"
            :key="group.package.id"
            class="space-y-2"
            data-test="package"
        >
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h2 class="text-base font-medium">
                    <bdi>{{ group.package.code }} {{ group.package.name }}</bdi>
                </h2>
                <p class="text-sm text-muted-foreground">
                    {{
                        group.package.planned_minutes === null
                            ? $t('planning:plan.package_sum', {
                                  hours: formatHours(
                                      group.package.allocated_minutes,
                                  ),
                              })
                            : $t('planning:plan.package_of', {
                                  hours: formatHours(
                                      group.package.allocated_minutes,
                                  ),
                                  planned: formatHours(
                                      group.package.planned_minutes,
                                  ),
                              })
                    }}
                    <strong
                        v-if="over(group.package) > 0"
                        class="text-foreground"
                        data-test="over-package"
                        >{{
                            $t('planning:plan.package_more', {
                                hours: formatHours(over(group.package)),
                            })
                        }}</strong
                    >
                </p>
            </div>
            <div
                class="overflow-x-auto rounded-lg border"
                tabindex="0"
                role="region"
                :aria-label="group.package.name"
            >
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th scope="col" class="p-3 text-start">
                                {{ $t('planning:plan.person') }}
                            </th>
                            <th scope="col" class="p-3 text-start">
                                {{ $t('planning:plan.period') }}
                            </th>
                            <th scope="col" class="p-3 text-start">
                                {{ $t('planning:plan.hours') }}
                            </th>
                            <th scope="col" class="p-3 text-start">
                                {{ $t('planning:plan.state') }}
                            </th>
                            <th v-if="can.delete" scope="col" class="p-3">
                                <span class="sr-only">{{
                                    $t('planning:plan.actions')
                                }}</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="a in group.rows"
                            :key="a.id"
                            class="border-t align-top"
                            data-test="allocation"
                        >
                            <th scope="row" class="p-3 text-start font-medium">
                                <s v-if="a.person?.left"
                                    ><bdi>{{ a.person.name }}</bdi></s
                                >
                                <bdi v-else-if="a.person">{{
                                    a.person.name
                                }}</bdi>
                                <template v-else>{{
                                    $t('planning:plan.nobody')
                                }}</template>
                                <span
                                    v-if="
                                        a.person &&
                                        !a.person.left &&
                                        !a.person.member
                                    "
                                    class="block text-xs font-normal"
                                    >{{ $t('planning:plan.not_member') }}</span
                                >
                            </th>
                            <td class="p-3">
                                <bdi>{{ formatDay(a.start_date) }}</bdi>
                                {{ $t('planning:plan.until') }}
                                <bdi>{{ formatDay(a.end_date) }}</bdi>
                            </td>
                            <td class="p-3">{{ hours(a) }}</td>
                            <td class="space-y-1 p-3">
                                <span class="block">{{
                                    $t(
                                        a.tentative
                                            ? 'planning:plan.is_tentative'
                                            : 'planning:plan.is_firm',
                                    )
                                }}</span>
                                <strong
                                    v-if="a.open_minutes > 0"
                                    class="block"
                                    data-test="open-hours"
                                    >{{
                                        $t('planning:plan.open_from', {
                                            hours: formatHours(a.open_minutes),
                                            day: formatDay(
                                                a.open_from ?? a.start_date,
                                            ),
                                        })
                                    }}</strong
                                >
                                <span
                                    v-for="week in a.weeks_over ?? []"
                                    :key="week.from"
                                    class="block font-medium"
                                    data-test="week-over"
                                    >{{
                                        $t('planning:plan.week_over', {
                                            day: formatDay(week.from),
                                            hours: formatHours(
                                                week.over_minutes,
                                            ),
                                        })
                                    }}</span
                                >
                            </td>
                            <td v-if="can.delete" class="p-3">
                                <div class="flex flex-wrap justify-end gap-2">
                                    <Button
                                        v-if="can.plan && group.package.open"
                                        size="sm"
                                        variant="outline"
                                        data-test="edit"
                                        @click="edit(a, null)"
                                        >{{
                                            $t(
                                                a.open_minutes > 0
                                                    ? 'planning:plan.give'
                                                    : 'planning:plan.change',
                                            )
                                        }}</Button
                                    >
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        data-test="delete"
                                        @click="removing = a"
                                        >{{
                                            $t('planning:plan.delete')
                                        }}</Button
                                    >
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
        <p v-if="can.plan && can.members" class="text-sm text-muted-foreground">
            {{ $t('planning:plan.missing') }}
            <Link
                :href="ProjectController.show(project.id)"
                class="underline underline-offset-4"
                >{{ $t('planning:plan.missing_link') }}</Link
            >
        </p>
    </div>

    <AllocationDialog
        v-if="can.plan"
        v-model:open="editing"
        :packages
        :members
        :allocation="current"
        :on
        :today
    />
    <FormDialog
        :open="removing !== null"
        :title="$t('planning:plan.delete_title')"
        :save="$t('planning:plan.delete')"
        :processing="deleting"
        @update:open="$event || (removing = null)"
        @submit="remove"
    >
        <p class="text-sm sm:col-span-2">
            {{ $t('planning:plan.delete_text') }}
        </p>
    </FormDialog>
</template>
