<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import ColorDot from '@/components/ColorDot.vue';
import ProjectListTabs from '../components/ProjectListTabs.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import { computed, ref } from 'vue';
import CategoryController from '@/actions/Modules/Projects/Http/CategoryController';
import HealthRuleController from '@/actions/Modules/Projects/Http/HealthRuleController';
import ProjectController from '@/actions/Modules/Projects/Http/ProjectController';
import ProjectFieldController from '@/actions/Modules/Projects/Http/ProjectFieldController';
import TemplateController from '@/actions/Modules/Projects/Http/TemplateController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';
import HealthBadge from '../components/HealthBadge.vue';
import HealthReasons from '../components/HealthReasons.vue';
import ProjectDialog from '../components/ProjectDialog.vue';
import { fieldText } from '../customFields';
import { byOther } from '../health';
import type { ProjectFormMeta, ProjectRow } from '../types';

const props = defineProps<{
    projects: {
        data: ProjectRow[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    status: string;
    /** The exact matches asked for on own fields, by field id. */
    filters: Record<string, string>;
    form: ProjectFormMeta;
}>();

// Health follows from the budget: a column only when it is shown for a project (BL-124).
const showHealth = computed(() =>
    props.projects.data.some((p) => p.health !== undefined),
);
const headings = computed(() => [
    'number',
    'name',
    'company',
    'hours',
    ...(showHealth.value ? ['health'] : []),
]);

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('projects:title'), href: ProjectController.index() },
        ],
    }),
});

const open = ref(false);

// Own fields (BL-052): a column for those the company wants in the list, a filter for each.
const columns = computed(() =>
    (props.form.fields ?? []).filter((f) => f.in_list),
);
const filtering = ref<Record<string, string>>(
    Object.fromEntries(
        (props.form.fields ?? []).map((f) => [f.id, props.filters[f.id] ?? '']),
    ),
);
const filtered = computed(() => Object.keys(props.filters).length > 0);

function applyFilter(): void {
    const field = Object.fromEntries(
        Object.entries(filtering.value).filter(([, value]) => value !== ''),
    );

    router.get(
        ProjectController.index.url(),
        {
            status: props.status,
            ...(Object.keys(field).length ? { field } : {}),
        },
        { preserveState: true },
    );
}
</script>

<template>
    <Head :title="$t('projects:title')" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="$t('projects:title')"
                about="project"
                :description="$t('projects:description')"
            />
            <div v-if="form.can.edit" class="flex flex-wrap gap-2">
                <Button v-if="form.can.fields" as-child variant="outline"
                    ><Link
                        :href="ProjectFieldController.edit()"
                        data-test="own-fields"
                        >{{ $t('projects:fields.title') }}</Link
                    ></Button
                >
                <Button v-if="form.can.fields" as-child variant="outline"
                    ><Link
                        :href="CategoryController.edit()"
                        data-test="service-categories"
                        >{{ $t('projects:categories.title') }}</Link
                    ></Button
                >
                <Button v-if="form.can.fields" as-child variant="outline"
                    ><Link
                        :href="HealthRuleController.edit()"
                        data-test="health-rules"
                        >{{ $t('projects:health_rules.title') }}</Link
                    ></Button
                >
                <Button as-child variant="outline"
                    ><Link
                        :href="TemplateController.index()"
                        data-test="templates"
                        >{{ $t('projects:templates.from') }}</Link
                    ></Button
                >
                <Button data-test="new-project" @click="open = true">
                    <Plus class="size-4" />
                    {{ $t('projects:new') }}
                </Button>
            </div>
        </div>
        <ProjectListTabs current="projects" :can-edit="form.can.edit" />

        <div class="flex flex-wrap gap-2">
            <Button
                v-for="s in form.statuses"
                :key="s"
                as-child
                class="shadow-none"
                :variant="s === status ? 'secondary' : 'outline'"
            >
                <Link
                    :href="
                        ProjectController.index({
                            query: {
                                status: s,
                                ...(filtered ? { field: filters } : {}),
                            },
                        })
                    "
                    :aria-current="s === status ? 'page' : undefined"
                    >{{ $t(`projects:status.${s}`) }}</Link
                >
            </Button>
        </div>

        <form
            v-if="(form.fields ?? []).length > 0"
            class="flex flex-wrap items-end gap-3"
            :aria-label="$t('projects:fields.filter')"
            data-test="field-filter"
            @submit.prevent="applyFilter"
        >
            <template v-for="field in form.fields" :key="field.id">
                <SelectField
                    v-if="field.type === 'select'"
                    v-model="filtering[field.id]"
                    :name="`field.${field.id}`"
                    :label="field.name"
                    :errors="{}"
                    :options="[
                        { value: '', text: $t('projects:fields.any') },
                        ...field.options.map((value) => ({
                            value,
                            text: value,
                        })),
                    ]"
                />
                <TextField
                    v-else
                    v-model="filtering[field.id]"
                    :name="`field.${field.id}`"
                    :type="field.type === 'date' ? 'date' : 'text'"
                    :decimal="field.type === 'number'"
                    :label="field.name"
                    :maxlength="255"
                    :errors="{}"
                />
            </template>
            <Button
                type="submit"
                variant="secondary"
                data-test="apply-filter"
                >{{ $t('projects:fields.apply') }}</Button
            >
            <Button v-if="filtered" as-child variant="ghost"
                ><Link
                    :href="ProjectController.index({ query: { status } })"
                    data-test="clear-filter"
                    >{{ $t('projects:fields.reset') }}</Link
                ></Button
            >
        </form>

        <EmptyState
            v-if="projects.data.length === 0"
            :title="$t('projects:empty')"
            :description="filtered ? undefined : $t('core:what.project.is')"
        >
            <Button
                v-if="form.can.edit && !filtered"
                data-test="new-project-empty"
                @click="open = true"
                >{{ $t('projects:new') }}</Button
            >
        </EmptyState>
        <div v-else class="relative overflow-x-auto rounded-lg border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            v-for="column in headings"
                            :key="column"
                            scope="col"
                            class="px-4 py-2 font-medium"
                            :class="[
                                column === 'hours' ? 'text-end' : 'text-start',
                                column === 'company' && 'max-sm:hidden',
                            ]"
                        >
                            {{ $t(`projects:field.${column}`) }}
                        </th>
                        <th
                            v-for="field in columns"
                            :key="field.id"
                            scope="col"
                            class="px-4 py-2 text-start font-medium"
                            dir="auto"
                        >
                            {{ field.name }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="project in projects.data"
                        :key="project.id"
                        class="border-t"
                    >
                        <td class="px-4 py-3">
                            <bdi class="font-mono text-xs">{{
                                project.number
                            }}</bdi>
                        </td>
                        <td class="px-4 py-3 font-medium">
                            <ColorDot :of="project.id" />
                            <Link
                                :href="ProjectController.show(project.id)"
                                class="text-link underline-offset-4 hover:underline"
                                dir="auto"
                                >{{ project.name }}</Link
                            >
                            <bdi
                                class="block truncate text-xs font-normal text-muted-foreground sm:hidden"
                                >{{ project.company }}</bdi
                            >
                        </td>
                        <td class="px-4 py-3 max-sm:hidden">
                            <bdi>{{ project.company }}</bdi>
                        </td>
                        <td
                            class="px-4 py-3 text-end whitespace-nowrap tabular-nums"
                        >
                            {{
                                project.budget_minutes
                                    ? $t('projects:hours_of', {
                                          booked: formatHours(
                                              project.booked_minutes,
                                          ),
                                          budget: formatHours(
                                              project.budget_minutes,
                                          ),
                                      })
                                    : $t('projects:hours', {
                                          booked: formatHours(
                                              project.booked_minutes,
                                          ),
                                      })
                            }}
                        </td>
                        <td
                            v-if="showHealth"
                            class="px-4 py-3 whitespace-nowrap"
                        >
                            <HealthBadge
                                v-if="project.health"
                                :health="project.health"
                                :other="byOther(project.health_reasons)"
                            />
                            <HealthReasons
                                class="mt-1"
                                :reasons="project.health_reasons ?? []"
                                :unknown="project.health_unknown"
                            />
                        </td>
                        <td
                            v-for="field in columns"
                            :key="field.id"
                            class="px-4 py-3"
                        >
                            <bdi>{{ fieldText(field, project.fields) }}</bdi>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div
            v-if="projects.prev_page_url || projects.next_page_url"
            class="flex gap-2"
        >
            <Button v-if="projects.prev_page_url" as-child variant="secondary"
                ><Link :href="projects.prev_page_url">{{
                    $t('projects:previous')
                }}</Link></Button
            >
            <Button v-if="projects.next_page_url" as-child variant="secondary"
                ><Link :href="projects.next_page_url">{{
                    $t('projects:next')
                }}</Link></Button
            >
        </div>
    </div>

    <ProjectDialog v-model:open="open" :meta="form" />
</template>
