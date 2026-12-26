<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import SavedViewController from '@/actions/App/Http/Controllers/SavedViewController';
import FormDialog from '@/components/FormDialog.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import type { Address, SavedView, SavedViewsBar } from '@/types/savedViews';

/** Lists under a name (S-1808, S-1809): open one, save what is shown now, put it on the dashboard. */
const props = defineProps<{
    saved: SavedViewsBar;
    /** What the list shows now and how, without what is usual. */
    address: Address;
}>();

const open = ref(false);
const editing = ref<SavedView | null>(null);
const form = useForm({
    list: props.saved.list,
    name: '',
    shared: '0',
    address: {} as Address,
});

const text = (address: Address): string =>
    JSON.stringify(
        Object.entries(address)
            .map(([k, v]) => [
                k,
                typeof v === 'string' ? v : Object.entries(v).sort(),
            ])
            .sort(),
    );
const same = (view: SavedView) => text(view.address) === text(props.address);
const views = computed(() => props.saved.views);
const plain = computed(() => Object.keys(props.address).length === 0);
// The filters of a list do not carry it on in the address.
const opened = ref(props.saved.opened);
watch(
    () => props.saved.opened,
    (now) => (opened.value = now ?? opened.value),
);
const current = computed(
    () =>
        views.value.find(same) ??
        (plain.value
            ? undefined
            : views.value.find((v) => v.id === opened.value)),
);
const changed = computed(() => !!current.value && !same(current.value));

function choose(id: string): void {
    router.visit(id ? SavedViewController.open.url(id) : props.saved.home);
}

function edit(view: SavedView | null): void {
    editing.value = view;
    form.clearErrors();
    form.name = view?.name ?? '';
    form.shared = view?.shared ? '1' : '0';
    form.address = props.address;
    open.value = true;
}

function save(): void {
    const done = {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    };

    if (editing.value) {
        form.put(SavedViewController.update.url(editing.value.id), done);
    } else {
        form.post(SavedViewController.store.url(), done);
    }
}

const stay = {
    preserveScroll: true,
    preserveState: true,
    onError: (e: Record<string, string>) =>
        void toast.error(Object.values(e)[0] ?? ''),
};

function remove(view: SavedView): void {
    if (window.confirm(t('core:views.remove_ask', { name: view.name }))) {
        router.delete(SavedViewController.destroy.url(view.id), stay);
    }
}
</script>

<template>
    <div
        v-if="views.length > 0 || !plain"
        class="flex flex-wrap items-end gap-2"
        data-test="saved-views"
    >
        <SelectField
            v-if="views.length > 0"
            class="w-full sm:w-64"
            :model-value="current?.id ?? ''"
            name="saved-view"
            :label="$t('core:views.title')"
            :errors="{}"
            :options="[
                { value: '', text: $t('core:views.choose') },
                ...views.map((v) => ({
                    value: v.id,
                    text: v.own
                        ? v.name
                        : $t('core:views.of_others', { name: v.name }),
                })),
            ]"
            @update:model-value="choose(String($event))"
        />
        <template v-if="current">
            <Button
                v-if="saved.tiles"
                size="sm"
                variant="outline"
                data-test="view-tile"
                @click="
                    router.put(
                        SavedViewController.tile.url(current.id),
                        { tile: !current.tile },
                        stay,
                    )
                "
                >{{
                    current.tile
                        ? $t('core:views.untile')
                        : $t('core:views.tile')
                }}</Button
            >
            <template v-if="current.own">
                <Button
                    size="sm"
                    variant="outline"
                    data-test="edit-view"
                    @click="edit(current)"
                    >{{
                        changed
                            ? $t('core:views.save_changes')
                            : $t('core:views.edit')
                    }}</Button
                >
            </template>
            <Button
                v-if="current.removable"
                size="sm"
                variant="ghost"
                data-test="remove-view"
                @click="remove(current)"
                >{{ $t('core:views.remove') }}</Button
            >
        </template>
        <Button
            v-if="current ? changed : !plain"
            size="sm"
            variant="outline"
            data-test="save-view"
            @click="edit(null)"
            >{{
                current ? $t('core:views.keep_new') : $t('core:views.keep')
            }}</Button
        >
    </div>

    <FormDialog
        v-model:open="open"
        :title="$t(editing ? 'core:views.save_changes' : 'core:views.keep')"
        :save="$t('core:common.save')"
        :processing="form.processing"
        @submit="save"
    >
        <TextField
            v-model="form.name"
            name="name"
            :label="$t('core:views.name')"
            :errors="form.errors"
            :maxlength="80"
            required
        />
        <SelectField
            v-model="form.shared"
            name="shared"
            :label="$t('core:views.for')"
            :errors="form.errors"
            :options="[
                { value: '0', text: $t('core:views.for_me') },
                { value: '1', text: $t('core:views.for_all') },
            ]"
        />
        <p class="text-sm text-muted-foreground sm:col-span-2">
            {{ $t('core:views.what') }}
        </p>
        <InputError class="sm:col-span-2" :message="form.errors.address" />
    </FormDialog>
</template>
