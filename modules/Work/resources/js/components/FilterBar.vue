<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';
import SearchController from '@/actions/Modules/Work/Http/SearchController';
import FormDialog from '@/components/FormDialog.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import type { Kept } from '../types';

/** Kept queries: open one, keep the one in the input, put it on the dashboard. */
const props = defineProps<{ filters: Kept[]; query: string }>();
const emit = defineEmits<{ open: [query: string] }>();

const open = ref(false);
const editing = ref<Kept | null>(null);
const form = useForm({ name: '', pql: '', shared: '0' });
const stay = {
    preserveScroll: true,
    preserveState: true,
    onError: (e: Record<string, string>) =>
        void toast.error(Object.values(e)[0] ?? ''),
};
const current = computed(() =>
    props.filters.find((f) => f.pql === props.query),
);

function edit(filter: Kept | null): void {
    editing.value = filter;
    form.clearErrors();
    form.name = filter?.name ?? '';
    form.pql = props.query;
    form.shared = filter?.shared ? '1' : '0';
    open.value = true;
}

function save(): void {
    const done = {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => (open.value = false),
    };

    if (editing.value) {
        form.put(SearchController.update.url(editing.value.id), done);
    } else {
        form.post(SearchController.store.url(), done);
    }
}

function remove(filter: Kept): void {
    if (window.confirm(t('work:confirm_delete'))) {
        router.delete(SearchController.destroy.url(filter.id), stay);
    }
}
</script>

<template>
    <div class="flex flex-wrap items-end gap-2">
        <SelectField
            v-if="filters.length > 0"
            class="min-w-56"
            :model-value="current?.id ?? ''"
            name="filter"
            :label="$t('work:kept.title')"
            :errors="{}"
            :options="[
                { value: '', text: $t('work:kept.choose') },
                ...filters.map((f) => ({
                    value: f.id,
                    text: f.own
                        ? f.name
                        : $t('work:kept.of_others', { name: f.name }),
                })),
            ]"
            @update:model-value="
                emit('open', filters.find((f) => f.id === $event)?.pql ?? '')
            "
        />
        <template v-if="current">
            <Button
                size="sm"
                variant="outline"
                :aria-pressed="current.tile"
                @click="
                    router.put(
                        SearchController.tile.url(current.id),
                        { tile: !current.tile },
                        stay,
                    )
                "
                >{{
                    current.tile ? $t('work:kept.untile') : $t('work:kept.tile')
                }}</Button
            >
            <template v-if="current.own">
                <Button size="sm" variant="outline" @click="edit(current)">{{
                    $t('work:edit_short')
                }}</Button>
                <Button size="sm" variant="ghost" @click="remove(current)">{{
                    $t('work:delete')
                }}</Button>
            </template>
        </template>
        <Button
            v-else-if="query !== ''"
            size="sm"
            variant="outline"
            data-test="keep-filter"
            @click="edit(null)"
            >{{ $t('work:kept.keep') }}</Button
        >
    </div>

    <FormDialog
        v-model:open="open"
        :title="$t('work:kept.keep')"
        :save="$t('core:common.save')"
        :processing="form.processing"
        @submit="save"
    >
        <TextField
            v-model="form.name"
            name="name"
            :label="$t('work:types.name')"
            :errors="form.errors"
            :maxlength="80"
            required
        />
        <SelectField
            v-model="form.shared"
            name="shared"
            :label="$t('work:kept.for')"
            :errors="form.errors"
            :options="[
                { value: '0', text: $t('work:kept.for_me') },
                { value: '1', text: $t('work:kept.for_all') },
            ]"
        />
        <TextField
            v-model="form.pql"
            class="sm:col-span-2"
            name="pql"
            :label="$t('work:pql.label')"
            :errors="form.errors"
            :maxlength="4000"
            required
        />
    </FormDialog>
</template>
