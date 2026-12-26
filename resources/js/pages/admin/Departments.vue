<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { Plus, UsersRound } from '@lucide/vue';
import { computed, ref } from 'vue';
import DepartmentController from '@/actions/App/Http/Controllers/Admin/DepartmentController';
import UserController from '@/actions/App/Http/Controllers/Admin/UserController';
import EmptyState from '@/components/EmptyState.vue';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { t } from '@/i18n/strings';

type Department = {
    id: string;
    name: string;
    lead_id: string | null;
    people: string[];
};

const props = defineProps<{
    departments: Department[];
    people: {
        id: string;
        name: string;
        active: boolean;
        department_id: string | null;
    }[];
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('core:users.title'), href: UserController.index() },
            {
                title: t('core:departments.title'),
                href: DepartmentController.index(),
            },
        ],
    }),
});

const nameOf = computed(() => new Map(props.people.map((p) => [p.id, p.name])));
const departmentOf = computed(
    () => new Map(props.departments.map((d) => [d.id, d.name])),
);

const open = ref(false);
const edited = ref<Department | null>(null);
const search = ref('');
const form = useForm({ name: '', lead_id: '', people: [] as string[] });
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
/** Who left is only offered where they already are. */
const offered = computed(() =>
    props.people.filter(
        (p) =>
            p.active ||
            edited.value?.people.includes(p.id) ||
            edited.value?.lead_id === p.id,
    ),
);
const found = computed(() => {
    const words = search.value.trim().toLocaleLowerCase();

    return offered.value.filter((p) =>
        p.name.toLocaleLowerCase().includes(words),
    );
});
const peopleError = computed(
    () =>
        Object.entries(errors.value).find(([key]) =>
            key.startsWith('people'),
        )?.[1],
);

function show(department: Department | null): void {
    edited.value = department;
    search.value = '';
    form.clearErrors();
    form.name = department?.name ?? '';
    form.lead_id = department?.lead_id ?? '';
    form.people = [...(department?.people ?? [])];
    open.value = true;
}

function save(): void {
    const options = {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    };
    // Who was in it when the window opened: whom somebody else added since then stays.
    const before = edited.value?.people;
    form.transform((d) => ({
        ...d,
        lead_id: d.lead_id || null,
        ...(before && { people_before: before }),
    }));

    if (edited.value) {
        form.put(DepartmentController.update.url(edited.value.id), options);
    } else {
        form.post(DepartmentController.store.url(), options);
    }
}

function remove(department: Department): void {
    if (
        window.confirm(
            t('core:departments.delete_question', { name: department.name }),
        )
    ) {
        router.delete(DepartmentController.destroy.url(department.id), {
            preserveScroll: true,
        });
    }
}
</script>

<template>
    <Head :title="$t('core:departments.title')" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-2">
            <Heading
                :title="$t('core:departments.title')"
                :description="$t('core:departments.description')"
            />
            <Button data-test="new-department" @click="show(null)"
                ><Plus class="size-4" />{{ $t('core:departments.new') }}</Button
            >
        </div>
        <EmptyState
            v-if="departments.length === 0"
            :icon="UsersRound"
            :title="$t('core:departments.none')"
            >{{ $t('core:departments.none_hint') }}</EmptyState
        >
        <ul v-else class="divide-y rounded-lg border">
            <li
                v-for="d in departments"
                :key="d.id"
                class="flex flex-wrap items-start justify-between gap-2 px-4 py-3"
                data-test="department-row"
            >
                <div class="min-w-0 space-y-1 text-sm">
                    <h2 class="text-base font-medium">
                        <bdi>{{ d.name }}</bdi>
                    </h2>
                    <p v-if="d.lead_id">
                        {{ $t('core:departments.lead') }}:
                        <bdi>{{ nameOf.get(d.lead_id) ?? '' }}</bdi>
                    </p>
                    <p class="text-muted-foreground">
                        {{
                            $t('core:departments.count', {
                                count: d.people.length,
                            })
                        }}<template v-if="d.people.length > 0"
                            >:
                            <bdi>{{
                                d.people
                                    .map((id) => nameOf.get(id) ?? '')
                                    .filter(Boolean)
                                    .join(', ')
                            }}</bdi></template
                        >
                    </p>
                </div>
                <div class="flex gap-2">
                    <Button
                        size="sm"
                        variant="secondary"
                        data-test="edit-department"
                        @click="show(d)"
                        >{{ $t('core:departments.edit') }}</Button
                    >
                    <Button
                        size="sm"
                        variant="outline"
                        data-test="delete-department"
                        @click="remove(d)"
                        >{{ $t('core:departments.delete') }}</Button
                    >
                </div>
            </li>
        </ul>
    </div>

    <FormDialog
        v-model:open="open"
        :title="
            edited ? $t('core:departments.edit') : $t('core:departments.new')
        "
        :description="$t('core:departments.dialog')"
        :save="$t('core:common.save')"
        :processing="form.processing"
        @submit="save"
    >
        <TextField
            v-model="form.name"
            name="name"
            :maxlength="100"
            :label="$t('core:departments.name')"
            :errors="errors"
            required
        />
        <SelectField
            v-model="form.lead_id"
            name="lead_id"
            :label="$t('core:departments.lead')"
            :hint="$t('core:departments.lead_hint')"
            :errors="errors"
            :options="[
                { value: '', text: $t('core:departments.no_lead') },
                ...offered.map((p) => ({ value: p.id, text: p.name })),
            ]"
        />
        <fieldset class="space-y-2 sm:col-span-2">
            <legend class="mb-1 text-sm font-medium">
                {{ $t('core:departments.people') }}
            </legend>
            <Input
                v-model="search"
                type="search"
                :aria-label="$t('core:departments.find')"
                :placeholder="$t('core:departments.find')"
                @keydown.enter.prevent
            />
            <div class="max-h-64 overflow-y-auto rounded-lg border">
                <label
                    v-for="p in found"
                    :key="p.id"
                    class="flex min-h-10 items-center gap-2 px-3 py-1 text-sm"
                >
                    <input
                        v-model="form.people"
                        type="checkbox"
                        :value="p.id"
                        name="people"
                    />
                    <bdi>{{ p.name }}</bdi>
                    <span
                        v-if="p.department_id && p.department_id !== edited?.id"
                        class="text-muted-foreground"
                        >{{
                            $t('core:departments.now_in', {
                                name: departmentOf.get(p.department_id) ?? '',
                            })
                        }}</span
                    >
                </label>
                <p
                    v-if="found.length === 0"
                    class="px-3 py-2 text-sm text-muted-foreground"
                >
                    {{ $t('core:users.none_found') }}
                </p>
            </div>
            <InputError :message="peopleError" />
        </fieldset>
    </FormDialog>
</template>
