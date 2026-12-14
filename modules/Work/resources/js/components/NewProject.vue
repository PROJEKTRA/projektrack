<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import { ref } from 'vue';
import ProjectController from '@/actions/Modules/Projects/Http/ProjectController';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';

/*
 * A project made from the task form (BL-092): name and customer are enough,
 * the rest has the usual values and is set in the project itself.
 */
const props = defineProps<{
    companies: { value: string; text: string }[];
    currency: string;
}>();
const emit = defineEmits<{ created: [id: string] }>();

const page = usePage<{ projects?: { id: string }[] }>();
const shown = ref(false);
const name = ref('');
const company = ref('');
const errors = ref<Record<string, string>>({});
const busy = ref(false);

function create(): void {
    // Enter gets here too, past the disabled button.
    if (busy.value || name.value.trim() === '' || company.value === '') {
        return;
    }

    const before = new Set((page.props.projects ?? []).map((p) => p.id));
    busy.value = true;
    router.post(
        ProjectController.store.url(),
        {
            name: name.value,
            company_id: company.value,
            billing_model: 'time_and_material',
            currency: props.currency,
            stay: true,
        },
        {
            preserveState: true,
            preserveScroll: true,
            onError: (given) => (errors.value = given),
            onFinish: () => (busy.value = false),
            onSuccess: (next) => {
                const made = (
                    (next.props.projects ?? []) as { id: string }[]
                ).find((p) => !before.has(p.id));
                if (made) {
                    emit('created', made.id);
                }
                shown.value = false;
                name.value = '';
                company.value = '';
                errors.value = {};
            },
        },
    );
}
</script>

<template>
    <div>
        <Button
            v-if="!shown"
            type="button"
            variant="ghost"
            size="sm"
            data-test="new-project-here"
            @click="shown = true"
            ><Plus class="size-4" aria-hidden="true" />{{
                $t('work:project.add')
            }}</Button
        >
        <p v-else-if="companies.length === 0" class="text-sm" role="status">
            {{ $t('work:project.no_customer') }}
        </p>
        <fieldset
            v-else
            class="grid gap-4 rounded-lg border p-4 sm:grid-cols-2"
        >
            <legend class="px-1 text-sm font-medium">
                {{ $t('work:project.add') }}
            </legend>
            <TextField
                v-model="name"
                name="project_name"
                :label="$t('work:project.name')"
                :errors="{ project_name: errors.name }"
                :maxlength="191"
                @keydown.enter.prevent="create"
            />
            <SelectField
                v-model="company"
                name="project_company"
                :label="$t('work:project.customer')"
                :errors="{ project_company: errors.company_id }"
                :options="[
                    { value: '', text: $t('work:project.choose_customer') },
                    ...companies,
                ]"
            />
            <div class="flex gap-2 sm:col-span-2">
                <Button
                    type="button"
                    size="sm"
                    data-test="create-project-here"
                    :disabled="busy || name.trim() === '' || company === ''"
                    @click="create"
                    >{{ $t('work:project.create') }}</Button
                >
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    @click="shown = false"
                    >{{ $t('core:common.cancel') }}</Button
                >
            </div>
        </fieldset>
    </div>
</template>
