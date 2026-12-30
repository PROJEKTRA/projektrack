<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import DeskController from '@/actions/Modules/ServiceDesk/Http/DeskController';
import FormDialog from '@/components/FormDialog.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import { filterFields } from '../filters';
import type { Choices, Queue } from '../types';

/** A queue of the company: what it holds, and in which order (S-1897). */
const props = defineProps<{ queue: Queue | null; choices: Choices }>();
const open = defineModel<boolean>('open', { required: true });

// Without another choice a queue holds what is open.
const OPEN = 'received,in_work,waiting';
const PARTS = [
    'company_id',
    'request_type_id',
    'priority',
    'status',
    'channel',
    'project_id',
    'assignee',
];
const form = useForm({
    name: '',
    sort: 'oldest',
    filter: {} as Record<string, string>,
    head_id: '',
    handed_only: false,
    people: [] as string[],
});
const errors = computed(() =>
    Object.fromEntries(
        Object.entries(form.errors as Record<string, string>).map(
            ([key, text]) => [key.replace('filter.', ''), text],
        ),
    ),
);
const fields = computed(() => filterFields(props.choices, true));

watch(open, (now) => {
    if (now) {
        form.clearErrors();
        form.name = props.queue?.name ?? '';
        form.sort = props.queue?.sort ?? 'oldest';
        form.head_id = props.queue?.head_id ?? '';
        form.handed_only = props.queue?.handed_only ?? false;
        form.people = [...(props.queue?.people ?? [])];
        form.filter = {
            ...Object.fromEntries(PARTS.map((p) => [p, ''])),
            ...(props.queue?.filter ?? { status: OPEN }),
        };
    }
});

function save(): void {
    const then = { onSuccess: () => (open.value = false) };

    if (props.queue) {
        form.put(DeskController.updateQueue.url(props.queue.key), then);
    } else {
        form.post(DeskController.storeQueue.url(), then);
    }
}

function remove(): void {
    if (
        props.queue &&
        window.confirm(
            t('servicedesk:queues.remove_confirm', { name: props.queue.name }),
        )
    ) {
        router.delete(DeskController.destroyQueue.url(props.queue.key), {
            onSuccess: () => (open.value = false),
        });
    }
}
</script>

<template>
    <FormDialog
        v-model:open="open"
        :title="$t(`servicedesk:queues.${queue ? 'edit' : 'add'}`)"
        :description="$t('servicedesk:queues.hint')"
        :save="$t('servicedesk:save')"
        :processing="form.processing"
        @submit="save"
    >
        <TextField
            v-model="form.name"
            class="sm:col-span-2"
            name="name"
            required
            :maxlength="80"
            :label="$t('servicedesk:queues.name')"
            :errors="errors"
        />
        <SelectField
            v-for="f in fields"
            :key="f.name"
            v-model="form.filter[f.name]"
            :name="f.name"
            :label="f.label"
            :errors="errors"
            :options="f.options"
        />
        <SelectField
            v-model="form.sort"
            name="sort"
            :label="$t('servicedesk:sort.label')"
            :errors="errors"
            :options="
                ['oldest', 'newest', 'priority', 'due'].map((v) => ({
                    value: v,
                    text: $t(`servicedesk:sort.${v}`),
                }))
            "
        />
        <SelectField
            v-model="form.head_id"
            name="head_id"
            :label="$t('servicedesk:queues.head')"
            :errors="errors"
            :options="[
                { value: '', text: $t('servicedesk:queues.no_head') },
                ...choices.people.map((p) => ({ value: p.id, text: p.name })),
            ]"
        />
        <label class="flex min-h-10 items-center gap-2 text-sm sm:col-span-2"
            ><input
                v-model="form.handed_only"
                type="checkbox"
                name="handed_only"
            />{{ $t('servicedesk:queues.handed_only') }}</label
        >
        <fieldset class="sm:col-span-2" data-test="queue-people">
            <legend class="mb-1 text-sm font-medium">
                {{ $t('servicedesk:queues.people') }}
            </legend>
            <div class="grid max-h-48 gap-x-4 overflow-y-auto sm:grid-cols-2">
                <label
                    v-for="p in choices.people"
                    :key="p.id"
                    class="flex min-h-10 items-center gap-2 text-sm"
                    ><input
                        v-model="form.people"
                        type="checkbox"
                        name="people"
                        :value="p.id"
                    />{{ p.name }}</label
                >
            </div>
            <p class="mt-1 text-sm text-muted-foreground">
                {{ $t('servicedesk:queues.people_hint') }}
            </p>
        </fieldset>
        <p class="text-sm text-muted-foreground sm:col-span-2">
            {{ $t('servicedesk:queues.rules_hint') }}
        </p>
        <div v-if="queue" class="sm:col-span-2">
            <Button
                type="button"
                variant="ghost"
                data-test="remove-queue"
                @click="remove"
                >{{ $t('servicedesk:queues.remove') }}</Button
            >
        </div>
    </FormDialog>
</template>
