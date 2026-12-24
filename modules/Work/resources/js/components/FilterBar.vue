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
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import type { Kept } from '../types';

/** Kept filters: open one, keep what the list shows now, put it on the dashboard. */
const props = defineProps<{
    filters: Kept[];
    query: string;
    /** The parts of the address that say what the list shows and how. */
    look: Record<string, string>;
    /** Nothing is set, so there is nothing to keep. */
    plain: boolean;
    /** The one that was opened; the list may show something else by now. */
    opened?: string;
}>();
const emit = defineEmits<{ open: [filter: Kept | null] }>();

const open = ref(false);
const editing = ref<Kept | null>(null);
const form = useForm({
    name: '',
    pql: '',
    shared: '0',
    look: {} as Record<string, string>,
});
const stay = {
    preserveScroll: true,
    preserveState: true,
    onError: (e: Record<string, string>) =>
        void toast.error(Object.values(e)[0] ?? ''),
};

/** Whether the list shows what was kept. One kept before S-1757 says nothing about the look. */
function same(f: Kept): boolean {
    const keys = Object.keys({ ...props.look, ...f.look });

    return (
        f.pql === props.query &&
        (f.look
            ? keys.every(
                  (k) =>
                      f.look?.[k] === props.look[k] ||
                      // One that names no columns shows those of the person.
                      (k === 'columns' && !f.look?.columns),
              )
            : f.pql !== '')
    );
}

const current = computed(
    () =>
        props.filters.find((f) => f.id === props.opened) ??
        props.filters.find(same),
);
const changed = computed(() => current.value && !same(current.value));

function edit(filter: Kept | null): void {
    editing.value = filter;
    form.clearErrors();
    form.name = filter?.name ?? '';
    form.pql = props.query;
    form.look = props.look;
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
                emit('open', filters.find((f) => f.id === $event) ?? null)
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
                <Button
                    size="sm"
                    variant="outline"
                    data-test="edit-filter"
                    @click="edit(current)"
                    >{{
                        changed
                            ? $t('work:kept.save_changes')
                            : $t('work:edit_short')
                    }}</Button
                >
                <Button size="sm" variant="ghost" @click="remove(current)">{{
                    $t('work:delete')
                }}</Button>
            </template>
        </template>
        <Button
            v-if="current ? changed : !plain"
            size="sm"
            variant="outline"
            data-test="keep-filter"
            @click="edit(null)"
            >{{
                current ? $t('work:kept.keep_new') : $t('work:kept.keep')
            }}</Button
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
            v-if="query !== ''"
            v-model="form.pql"
            class="sm:col-span-2"
            name="pql"
            :label="$t('work:pql.label')"
            :errors="form.errors"
            :maxlength="4000"
            required
        />
        <p class="text-sm text-muted-foreground sm:col-span-2">
            {{ $t('work:kept.what') }}
        </p>
        <InputError
            v-if="query === ''"
            class="sm:col-span-2"
            :message="form.errors.pql"
        />
    </FormDialog>
</template>
