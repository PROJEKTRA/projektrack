<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { nextTick, ref } from 'vue';
import RuleController from '@/actions/Modules/Automation/Http/RuleController';
import AccountController from '@/actions/Modules/AutomationPro/Http/AccountController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';

type Role = { id: string; name: string };
type Account = {
    id: string;
    name: string;
    roles: Role[];
    /** Only who has every right of the account changes it. */
    may_change: boolean;
};

defineProps<{
    accounts: Account[];
    roles: Role[];
    most: number;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('automation:title'), href: RuleController.index() },
            {
                title: t('automation_pro:accounts.title'),
                href: AccountController.index(),
            },
        ],
    }),
});

const form = useForm({ name: '', roles: [] as string[] });
const edited = ref<Account | null>(null);
const box = ref<HTMLFormElement>();

function open(account: Account | null): void {
    edited.value = account;
    form.clearErrors();
    form.name = account?.name ?? '';
    form.roles = account?.roles.map((r) => r.id) ?? [];
    void nextTick(() =>
        box.value?.querySelector<HTMLInputElement>('input')?.focus(),
    );
}

function save(): void {
    const done = { preserveScroll: true, onSuccess: () => open(null) };

    if (edited.value) {
        form.put(AccountController.update.url(edited.value.id), done);
    } else {
        form.post(AccountController.store.url(), done);
    }
}

function remove(account: Account): void {
    if (
        window.confirm(
            t('automation_pro:accounts.confirm', { name: account.name }),
        )
    ) {
        router.delete(AccountController.destroy.url(account.id), {
            preserveScroll: true,
        });
    }
}
</script>

<template>
    <Head :title="$t('automation_pro:accounts.title')" />

    <div class="max-w-3xl space-y-6 px-4 py-6">
        <Heading
            :title="$t('automation_pro:accounts.title')"
            :description="$t('automation_pro:accounts.description')"
        />

        <form
            v-if="edited || accounts.length < most"
            ref="box"
            class="space-y-4 rounded-lg border p-4"
            @submit.prevent="save"
        >
            <h2 class="text-lg font-medium">
                {{
                    edited
                        ? $t('automation_pro:accounts.edit', {
                              name: edited.name,
                          })
                        : $t('automation_pro:accounts.new')
                }}
            </h2>
            <TextField
                v-model="form.name"
                name="name"
                :label="$t('automation_pro:accounts.name')"
                :errors="form.errors"
                :maxlength="120"
                required
            />
            <fieldset class="space-y-2" aria-describedby="roles-hint">
                <legend class="mb-1 text-sm font-medium">
                    {{ $t('core:users.roles') }}
                </legend>
                <label
                    v-for="role in roles"
                    :key="role.id"
                    class="flex min-h-9 items-center gap-2 text-sm"
                >
                    <input
                        v-model="form.roles"
                        type="checkbox"
                        name="roles"
                        class="size-4 accent-primary"
                        :value="role.id"
                    />
                    <bdi>{{ role.name }}</bdi>
                </label>
                <p id="roles-hint" class="text-sm text-muted-foreground">
                    {{ $t('automation_pro:accounts.roles_hint') }}
                </p>
                <InputError :message="form.errors.roles" />
            </fieldset>
            <div class="flex flex-wrap gap-2">
                <Button
                    type="submit"
                    :disabled="form.processing"
                    data-test="save-account"
                    >{{ $t('core:common.save') }}</Button
                >
                <Button
                    v-if="edited"
                    type="button"
                    variant="outline"
                    @click="open(null)"
                    >{{ $t('core:common.cancel') }}</Button
                >
            </div>
        </form>

        <EmptyState
            v-if="accounts.length === 0"
            :title="$t('automation_pro:accounts.empty')"
            :description="$t('automation_pro:accounts.empty_hint')"
        />
        <ul v-else class="divide-y rounded-lg border">
            <li
                v-for="a in accounts"
                :key="a.id"
                class="flex flex-wrap items-center justify-between gap-3 p-4"
            >
                <div class="min-w-0 space-y-1">
                    <bdi class="font-medium">{{ a.name }}</bdi>
                    <p class="text-sm text-muted-foreground">
                        <bdi v-for="(r, i) in a.roles" :key="r.id"
                            >{{ i > 0 ? ' · ' : '' }}{{ r.name }}</bdi
                        >
                    </p>
                    <p
                        v-if="!a.may_change"
                        class="text-sm text-muted-foreground"
                    >
                        {{ $t('automation_pro:accounts.more_rights') }}
                    </p>
                </div>
                <div v-if="a.may_change" class="flex flex-wrap gap-2">
                    <Button variant="outline" @click="open(a)">{{
                        $t('automation_pro:accounts.change')
                    }}</Button>
                    <Button variant="ghost" @click="remove(a)">{{
                        $t('automation_pro:connections.delete')
                    }}</Button>
                </div>
            </li>
        </ul>
    </div>
</template>
