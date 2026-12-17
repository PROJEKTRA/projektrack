<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { toast } from 'vue-sonner';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type { Options } from '../types';

/** A task by its title alone; what else the company asks for is asked in the dialog. */
const props = defineProps<{
    projectId: string;
    types: Options['types'];
    /** Of a board that shows one sprint: the task belongs to it. */
    sprintId?: string;
}>();
const emit = defineEmits<{ more: [title: string] }>();

const form = useForm({ title: '' });
/** A plain task, or what the project offers at its level. */
const type = computed(() => {
    const own = props.types.filter((x) => x.level === 0);

    return (own.find((x) => x.standard === 'task') ?? own[0])?.id;
});

function add(): void {
    if (form.title.trim() === '' || form.processing) {
        return;
    }

    form.transform((data) => ({
        ...data,
        issue_type_id: type.value,
        ...(props.sprintId ? { sprint_id: props.sprintId } : {}),
    })).post(IssueController.store.url(props.projectId), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => form.reset(),
        onError: (e) => {
            void toast.error(Object.values(e)[0] ?? '');
            emit('more', form.title);
            form.reset();
        },
    });
}
</script>

<template>
    <form
        v-if="type"
        class="flex max-w-xl gap-2"
        data-test="quick-add"
        @submit.prevent="add"
    >
        <Input
            v-model="form.title"
            name="quick_title"
            :aria-label="$t('work:quick.title')"
            :placeholder="$t('work:quick.title')"
            :maxlength="200"
            autocomplete="off"
            enterkeyhint="done"
            :readonly="form.processing"
        />
        <Button
            type="submit"
            variant="secondary"
            :disabled="form.processing || form.title.trim() === ''"
            >{{ $t('work:quick.add') }}</Button
        >
    </form>
</template>
