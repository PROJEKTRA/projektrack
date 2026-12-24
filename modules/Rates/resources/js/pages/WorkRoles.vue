<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { BriefcaseBusiness, Plus } from '@lucide/vue';
import { computed, ref } from 'vue';
import RateController from '@/actions/Modules/Rates/Http/RateController';
import WorkRoleController from '@/actions/Modules/Rates/Http/WorkRoleController';
import EmptyState from '@/components/EmptyState.vue';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import RateTabs from '../components/RateTabs.vue';

type Person = {
    id: string;
    user: string;
    valid_from: string;
    valid_to: string | null;
};
type Role = {
    id: string;
    name: string;
    retired: boolean;
    deletable: boolean;
    people: Person[];
    projects: { id: string; project: string; user: string }[];
    work_packages: number;
    use: Record<string, number>;
};
type Option = { value: string; text: string };

const props = defineProps<{
    roles: Role[];
    choices: { user: Option[]; project: Option[] };
    today: string;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('rates:title'), href: RateController.index() },
            {
                title: t('rates:roles.title'),
                href: WorkRoleController.index(),
            },
        ],
    }),
});

const search = ref('');
/** By the name of the role, of a person or of a project. */
const shown = computed(() => {
    const wanted = search.value.trim().toLocaleLowerCase();

    return wanted === ''
        ? props.roles
        : props.roles.filter((role) =>
              [
                  role.name,
                  ...role.people.map((p) => p.user),
                  ...role.projects.flatMap((p) => [p.project, p.user]),
              ].some((text) => text.toLocaleLowerCase().includes(wanted)),
          );
});

const keep = { preserveScroll: true };

const createOpen = ref(false);
const create = useForm({ name: '' });
function saveNew(): void {
    create.post(RateController.jobRole.url(), {
        ...keep,
        onSuccess: () => {
            createOpen.value = false;
            create.reset();
        },
    });
}

const renaming = ref<Role | null>(null);
const rename = useForm({ name: '' });
function askRename(role: Role): void {
    renaming.value = role;
    rename.name = role.name;
    rename.clearErrors();
}
function saveName(): void {
    if (renaming.value) {
        rename.put(RateController.updateJobRole.url(renaming.value.id), {
            ...keep,
            onSuccess: () => (renaming.value = null),
        });
    }
}

function setRetired(role: Role, retired: boolean): void {
    router.put(
        RateController.updateJobRole.url(role.id),
        { name: role.name, retired },
        keep,
    );
}

const assigning = ref<Role | null>(null);
const assign = useForm({
    user_id: '',
    job_role_id: '',
    valid_from: props.today,
});
function askAssign(role: Role): void {
    assigning.value = role;
    // Empty every time: after a save the form would otherwise offer the last choices again.
    assign.user_id = '';
    assign.valid_from = props.today;
    assign.clearErrors();
    assign.job_role_id = role.id;
}
function saveAssign(): void {
    assign.post(RateController.assign.url(), {
        ...keep,
        onSuccess: () => (assigning.value = null),
    });
}

const adding = ref<Role | null>(null);
const inProject = useForm({ project_id: '', user_id: '', job_role_id: '' });
function askProject(role: Role): void {
    adding.value = role;
    inProject.project_id = '';
    inProject.user_id = '';
    inProject.clearErrors();
    inProject.job_role_id = role.id;
}
function saveProject(): void {
    inProject.post(RateController.projectRole.url(), {
        ...keep,
        onSuccess: () => (adding.value = null),
    });
}

/** A job role ends on a day; a later end can be brought forward. */
const endable = (person: Person) =>
    !person.valid_to || person.valid_to >= props.today;
const ending = ref<Person | null>(null);
const end = useForm({ valid_to: props.today });
function askEnd(person: Person): void {
    ending.value = person;
    end.clearErrors();
    end.valid_to = props.today;
}
function saveEnd(): void {
    if (ending.value) {
        end.post(RateController.endRole.url(ending.value.id), {
            ...keep,
            onSuccess: () => (ending.value = null),
        });
    }
}

function removeFromProject(id: string): void {
    router.delete(RateController.removeProjectRole.url(id), keep);
}

// The role of the dialog is read from the page again, so a refusal shows what names it now.
const deletingId = ref<string | null>(null);
const deleting = computed(
    () => props.roles.find((role) => role.id === deletingId.value) ?? null,
);
const removal = useForm({});
const removalError = computed(
    () => (removal.errors as Record<string, string | undefined>).role,
);
const unassigned = computed(
    () =>
        deleting.value !== null &&
        deleting.value.people.length === 0 &&
        deleting.value.projects.length === 0 &&
        deleting.value.work_packages === 0,
);
function askDelete(role: Role): void {
    removal.clearErrors();
    deletingId.value = role.id;
}
const deleteAction = computed(() => {
    if (deleting.value?.deletable) {
        return t('rates:roles.delete');
    }

    // With history the dialog offers to retire; a retired role has nothing left to do.
    return deleting.value?.retired ? '' : t('rates:role.retire');
});
function confirmDelete(): void {
    const role = deleting.value;

    if (!role) {
        return;
    }

    if (role.deletable) {
        removal.delete(WorkRoleController.destroy.url(role.id), {
            ...keep,
            onSuccess: () => (deletingId.value = null),
        });
    } else {
        setRetired(role, true);
        deletingId.value = null;
    }
}

const period = (person: Person): string =>
    person.valid_to
        ? t('rates:roles.period', {
              from: formatDay(person.valid_from),
              to: formatDay(person.valid_to),
          })
        : t('rates:roles.since', { from: formatDay(person.valid_from) });
const errorsOf = (form: { errors: object }) =>
    form.errors as Record<string, string | undefined>;
</script>

<template>
    <Head :title="$t('rates:roles.title')" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                class="min-w-0 flex-1 basis-96"
                :title="$t('rates:roles.title')"
                :description="$t('rates:roles.description')"
            />
            <Button
                class="min-h-10"
                data-test="new-role"
                @click="createOpen = true"
                ><Plus class="size-4" />{{ $t('rates:role.new') }}</Button
            >
        </div>
        <RateTabs current="roles" />

        <EmptyState
            v-if="roles.length === 0"
            :icon="BriefcaseBusiness"
            :title="$t('rates:roles.empty')"
        />
        <template v-else>
            <TextField
                v-model="search"
                name="search"
                type="search"
                class="max-w-md"
                :label="$t('rates:roles.search')"
                :errors="{}"
            />
            <p
                v-if="shown.length === 0"
                class="text-sm text-muted-foreground"
                data-test="no-match"
            >
                {{ $t('rates:roles.none_found') }}
            </p>
            <ul class="space-y-4">
                <li
                    v-for="role in shown"
                    :key="role.id"
                    class="space-y-4 rounded-lg border p-4"
                    :data-test="`role-${role.id}`"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-3"
                    >
                        <h2
                            class="flex min-w-0 flex-wrap items-center gap-2 text-lg font-semibold wrap-anywhere"
                        >
                            <bdi>{{ role.name }}</bdi>
                            <Badge v-if="role.retired" variant="secondary">{{
                                $t('rates:role.retired')
                            }}</Badge>
                        </h2>
                        <div class="flex flex-wrap gap-2">
                            <template v-if="!role.retired">
                                <Button
                                    variant="secondary"
                                    class="min-h-10"
                                    :data-test="`assign-${role.id}`"
                                    @click="askAssign(role)"
                                    >{{ $t('rates:roles.assign') }}</Button
                                >
                                <Button
                                    variant="secondary"
                                    class="min-h-10"
                                    :data-test="`add-project-${role.id}`"
                                    @click="askProject(role)"
                                    >{{ $t('rates:roles.add_project') }}</Button
                                >
                            </template>
                            <Button
                                variant="ghost"
                                class="min-h-10"
                                :data-test="`rename-role-${role.id}`"
                                @click="askRename(role)"
                                >{{ $t('rates:role.rename') }}</Button
                            >
                            <Button
                                variant="ghost"
                                class="min-h-10"
                                :data-test="`retire-role-${role.id}`"
                                @click="setRetired(role, !role.retired)"
                                >{{
                                    role.retired
                                        ? $t('rates:role.restore')
                                        : $t('rates:role.retire')
                                }}</Button
                            >
                            <Button
                                variant="ghost"
                                class="min-h-10 text-destructive"
                                :data-test="`delete-role-${role.id}`"
                                @click="askDelete(role)"
                                >{{ $t('rates:roles.delete') }}</Button
                            >
                        </div>
                    </div>

                    <div class="grid gap-4 text-sm lg:grid-cols-2">
                        <section class="min-w-0 space-y-1">
                            <h3 class="font-medium">
                                {{ $t('rates:roles.people') }}
                            </h3>
                            <p
                                v-if="role.people.length === 0"
                                class="text-muted-foreground"
                            >
                                {{ $t('rates:roles.no_people') }}
                            </p>
                            <ul v-else class="divide-y">
                                <li
                                    v-for="person in role.people"
                                    :key="person.id"
                                    class="flex min-h-10 flex-wrap items-center justify-between gap-2 py-1"
                                >
                                    <span
                                        class="min-w-0 wrap-anywhere"
                                        :class="
                                            endable(person)
                                                ? ''
                                                : 'text-muted-foreground'
                                        "
                                        ><bdi>{{ person.user }}</bdi>
                                        <span
                                            class="block text-xs text-muted-foreground"
                                            ><bdi>{{
                                                period(person)
                                            }}</bdi></span
                                        ></span
                                    >
                                    <Button
                                        v-if="endable(person)"
                                        variant="ghost"
                                        class="min-h-10"
                                        :aria-label="
                                            $t('rates:roles.end_named', {
                                                user: person.user,
                                            })
                                        "
                                        :data-test="`end-role-${person.id}`"
                                        @click="askEnd(person)"
                                        >{{ $t('rates:end') }}</Button
                                    >
                                </li>
                            </ul>
                        </section>
                        <section class="min-w-0 space-y-1">
                            <h3 class="font-medium">
                                {{ $t('rates:roles.projects') }}
                            </h3>
                            <p
                                v-if="role.projects.length === 0"
                                class="text-muted-foreground"
                            >
                                {{ $t('rates:roles.no_projects') }}
                            </p>
                            <ul v-else class="divide-y">
                                <li
                                    v-for="work in role.projects"
                                    :key="work.id"
                                    class="flex min-h-10 flex-wrap items-center justify-between gap-2 py-1"
                                >
                                    <span class="min-w-0 wrap-anywhere"
                                        ><bdi>{{ work.project }}</bdi>
                                        <span
                                            class="block text-xs text-muted-foreground"
                                            ><bdi>{{ work.user }}</bdi></span
                                        ></span
                                    >
                                    <Button
                                        variant="ghost"
                                        class="min-h-10"
                                        :aria-label="
                                            $t('rates:role.remove_named', {
                                                role: role.name,
                                                user: work.user,
                                            })
                                        "
                                        :data-test="`remove-project-${work.id}`"
                                        @click="removeFromProject(work.id)"
                                        >{{ $t('rates:role.remove') }}</Button
                                    >
                                </li>
                            </ul>
                        </section>
                    </div>

                    <div class="space-y-1 text-sm text-muted-foreground">
                        <p>
                            {{
                                $t('rates:roles.packages', {
                                    count: role.work_packages,
                                })
                            }}
                        </p>
                        <p :data-test="`used-${role.id}`">
                            <template v-if="role.deletable">{{
                                $t('rates:roles.unused')
                            }}</template>
                            <template v-else
                                >{{ $t('rates:roles.used_in') }}:
                                <span
                                    v-for="(count, kind) in role.use"
                                    :key="kind"
                                    class="me-3 inline-block"
                                    >{{
                                        $t(`rates:roles.used.${kind}`, {
                                            count,
                                        })
                                    }}</span
                                ></template
                            >
                        </p>
                    </div>
                </li>
            </ul>
        </template>
    </div>

    <FormDialog
        v-model:open="createOpen"
        :title="$t('rates:role.new')"
        :save="$t('rates:save')"
        :processing="create.processing"
        @submit="saveNew"
    >
        <TextField
            v-model="create.name"
            name="name"
            :label="$t('rates:field.name')"
            :errors="errorsOf(create)"
            required
        />
    </FormDialog>
    <FormDialog
        :open="renaming !== null"
        :title="$t('rates:role.rename_title')"
        :save="$t('rates:save')"
        :processing="rename.processing"
        @update:open="(open: boolean) => !open && (renaming = null)"
        @submit="saveName"
    >
        <TextField
            v-model="rename.name"
            name="name"
            :label="$t('rates:field.name')"
            :errors="errorsOf(rename)"
            required
        />
    </FormDialog>
    <FormDialog
        :open="assigning !== null"
        :title="$t('rates:role.assign')"
        :description="assigning?.name"
        :save="$t('rates:save')"
        :processing="assign.processing"
        @update:open="(open: boolean) => !open && (assigning = null)"
        @submit="saveAssign"
    >
        <SelectField
            v-model="assign.user_id"
            name="user_id"
            :label="$t('rates:scope.user')"
            :errors="errorsOf(assign)"
            :options="[{ value: '', text: '' }, ...choices.user]"
        />
        <TextField
            v-model="assign.valid_from"
            name="valid_from"
            type="date"
            :label="$t('rates:field.valid_from')"
            :errors="errorsOf(assign)"
            required
        />
        <InputError
            class="sm:col-span-2"
            :message="errorsOf(assign).job_role_id"
        />
    </FormDialog>
    <FormDialog
        :open="adding !== null"
        :title="$t('rates:role.add_in_project')"
        :description="adding?.name"
        :save="$t('rates:save')"
        :processing="inProject.processing"
        @update:open="(open: boolean) => !open && (adding = null)"
        @submit="saveProject"
    >
        <SelectField
            v-model="inProject.project_id"
            name="project_id"
            :label="$t('rates:scope.project')"
            :errors="errorsOf(inProject)"
            :options="[{ value: '', text: '' }, ...choices.project]"
        />
        <SelectField
            v-model="inProject.user_id"
            name="user_id"
            :label="$t('rates:scope.user')"
            :errors="errorsOf(inProject)"
            :options="[{ value: '', text: '' }, ...choices.user]"
        />
        <InputError
            class="sm:col-span-2"
            :message="errorsOf(inProject).job_role_id"
        />
    </FormDialog>
    <FormDialog
        :open="ending !== null"
        :title="$t('rates:role.end')"
        :description="ending?.user"
        :save="$t('rates:end')"
        :processing="end.processing"
        @update:open="(open: boolean) => !open && (ending = null)"
        @submit="saveEnd"
    >
        <TextField
            v-model="end.valid_to"
            name="valid_to"
            type="date"
            :label="$t('rates:field.valid_to')"
            :errors="errorsOf(end)"
            required
        />
    </FormDialog>
    <FormDialog
        :open="deleting !== null"
        :title="$t('rates:roles.delete_title', { role: deleting?.name ?? '' })"
        :save="deleteAction"
        :processing="removal.processing"
        @update:open="(open: boolean) => !open && (deletingId = null)"
        @submit="confirmDelete"
    >
        <div
            v-if="deleting"
            class="space-y-3 text-sm sm:col-span-2"
            data-test="delete-dialog"
        >
            <template v-if="deleting.deletable">
                <p v-if="unassigned">
                    {{ $t('rates:roles.delete_unassigned') }}
                </p>
                <template v-else>
                    <p>{{ $t('rates:roles.delete_hint') }}</p>
                    <p
                        v-if="deleting.people.length"
                        class="text-muted-foreground"
                    >
                        {{ $t('rates:roles.delete_ended_note') }}
                    </p>
                    <ul class="list-disc space-y-1 ps-5">
                        <li v-for="person in deleting.people" :key="person.id">
                            <bdi>{{ person.user }}</bdi>,
                            <bdi>{{ period(person) }}</bdi>
                        </li>
                        <li v-for="work in deleting.projects" :key="work.id">
                            <bdi>{{ work.project }}</bdi>,
                            <bdi>{{ work.user }}</bdi>
                        </li>
                        <li v-if="deleting.work_packages > 0">
                            {{
                                $t('rates:roles.packages', {
                                    count: deleting.work_packages,
                                })
                            }}
                        </li>
                    </ul>
                    <p v-if="deleting.work_packages > 0">
                        {{ $t('rates:roles.packages_open') }}
                    </p>
                </template>
            </template>
            <template v-else>
                <p>{{ $t('rates:roles.kept') }}</p>
                <ul class="list-disc space-y-1 ps-5">
                    <li v-for="(count, kind) in deleting.use" :key="kind">
                        {{ $t(`rates:roles.used.${kind}`, { count }) }}
                    </li>
                </ul>
                <p>
                    {{
                        deleting.retired
                            ? $t('rates:roles.kept_retired')
                            : $t('rates:roles.kept_retire')
                    }}
                </p>
            </template>
            <InputError :message="removalError" />
        </div>
    </FormDialog>
</template>
