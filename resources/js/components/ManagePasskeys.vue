<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { KeyRound } from '@lucide/vue';
import { onMounted, ref } from 'vue';
import PasskeyController from '@/actions/App/Http/Controllers/Settings/PasskeyController';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { createPasskey, passkeysWork } from '@/lib/passkeys';

export type Passkey = {
    id: string;
    name: string;
    address: string;
    /** A password store may copy it to other devices. */
    copied: boolean;
    last_used_at: string | null;
};

defineProps<{ passkeys: Passkey[] }>();

// Asked in the browser: the server does not know what it can do.
const works = ref(false);
onMounted(() => (works.value = passkeysWork()));

const open = ref(false);
/** The one that gets another name; none while a new one is made. */
const renaming = ref<Passkey | null>(null);
const form = useForm({ name: '' });
const failed = ref('');

function start(passkey: Passkey | null): void {
    renaming.value = passkey;
    failed.value = '';
    form.clearErrors();
    form.name = passkey?.name ?? '';
    open.value = true;
}

function submit(): void {
    if (renaming.value) {
        form.put(PasskeyController.update.url(renaming.value.id), {
            preserveScroll: true,
            onSuccess: () => (open.value = false),
        });

        return;
    }

    form.post(PasskeyController.start.url(), {
        preserveScroll: true,
        onSuccess: (page) => {
            const options = (
                page.flash as {
                    passkey?: PublicKeyCredentialCreationOptionsJSON;
                }
            ).passkey;

            if (options) {
                void create(options);
            }
        },
    });
}

async function create(
    options: PublicKeyCredentialCreationOptionsJSON,
): Promise<void> {
    const credential = await createPasskey(options);

    if (credential === null) {
        failed.value = t('core:passkeys.device_refused');

        return;
    }

    router.post(
        PasskeyController.store.url(),
        { credential: credential as never },
        {
            preserveScroll: true,
            onSuccess: () => (open.value = false),
            onError: (errors) => (failed.value = errors.credential ?? ''),
        },
    );
}

function remove(passkey: Passkey): void {
    if (window.confirm(t('core:passkeys.remove_ask', { name: passkey.name }))) {
        router.delete(PasskeyController.destroy.url(passkey.id), {
            preserveScroll: true,
        });
    }
}
</script>

<template>
    <div v-if="works || passkeys.length" class="space-y-6" data-test="passkeys">
        <Heading
            variant="small"
            :title="$t('core:passkeys.title')"
            :description="$t('core:passkeys.description')"
        />

        <ul
            v-if="passkeys.length"
            class="divide-y rounded-lg border"
            :aria-label="$t('core:passkeys.title')"
        >
            <li
                v-for="passkey in passkeys"
                :key="passkey.id"
                class="flex flex-wrap items-center gap-3 px-4 py-3"
                data-test="passkey"
            >
                <KeyRound
                    class="size-5 shrink-0 text-muted-foreground"
                    aria-hidden="true"
                />
                <div class="min-w-0 flex-1 space-y-0.5">
                    <p class="text-sm font-medium">
                        <bdi>{{ passkey.name }}</bdi>
                    </p>
                    <p class="text-sm text-muted-foreground tabular-nums">
                        <bdi dir="ltr">{{ passkey.address }}</bdi><span
                            aria-hidden="true"
                        >
                            &middot; </span
                        >{{
                            passkey.last_used_at
                                ? $t('core:passkeys.last_used', {
                                      date: formatDateTime(
                                          passkey.last_used_at,
                                      ),
                                  })
                                : $t('core:passkeys.never_used')
                        }}
                    </p>
                    <p
                        v-if="passkey.copied"
                        class="text-xs text-muted-foreground"
                        data-test="passkey-copied"
                    >
                        {{ $t('core:passkeys.copied') }}
                    </p>
                </div>
                <Button
                    size="sm"
                    variant="ghost"
                    :aria-label="
                        $t('core:passkeys.rename_label', { name: passkey.name })
                    "
                    data-test="rename-passkey"
                    @click="start(passkey)"
                    >{{ $t('core:passkeys.rename') }}</Button
                >
                <Button
                    size="sm"
                    variant="ghost"
                    :aria-label="
                        $t('core:passkeys.remove_label', { name: passkey.name })
                    "
                    data-test="remove-passkey"
                    @click="remove(passkey)"
                    >{{ $t('core:passkeys.remove') }}</Button
                >
            </li>
        </ul>

        <Button
            v-if="works"
            variant="outline"
            data-test="add-passkey"
            @click="start(null)"
            >{{ $t('core:passkeys.add') }}</Button
        >

        <FormDialog
            v-model:open="open"
            :title="
                renaming ? $t('core:passkeys.rename') : $t('core:passkeys.add')
            "
            :description="renaming ? undefined : $t('core:passkeys.add_help')"
            :save="
                renaming ? $t('core:common.save') : $t('core:passkeys.create')
            "
            :processing="form.processing"
            @submit="submit"
        >
            <TextField
                v-model="form.name"
                name="name"
                :label="$t('core:passkeys.name')"
                :errors="form.errors"
                required
                :maxlength="80"
            />
            <InputError role="alert" :message="failed" />
        </FormDialog>
    </div>
</template>
