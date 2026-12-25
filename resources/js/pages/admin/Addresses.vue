<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AddressController from '@/actions/App/Http/Controllers/Admin/AddressController';
import EntryValue from '@/components/EntryValue.vue';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';

type Address = { id: string; host: string; primary: boolean; current: boolean };
type Claim = { id: string; host: string; entry: string; value: string };

defineProps<{ addresses: Address[]; claims: Claim[]; target: string }>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('core:addresses.title'),
                href: AddressController.index(),
            },
        ],
    }),
});

const form = useForm({ host: '' });

function enter(): void {
    form.submit(AddressController.store(), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
}

const page = usePage();
const refused = computed(() => page.props.errors.address);
// The address whose button was pressed: a message belongs beside it.
const asked = ref<string | null>(null);
const busy = ref(false);

function run(id: string, action: { url: string; method: 'post' | 'delete' }) {
    asked.value = id;
    router.visit(action.url, {
        method: action.method,
        preserveScroll: true,
        // The page stays, so that a message finds its place.
        preserveState: true,
        onStart: () => (busy.value = true),
        onFinish: () => (busy.value = false),
    });
}

const removing = ref<{ id: string; host: string } | null>(null);

function remove(): void {
    const id = removing.value?.id;
    removing.value = null;

    if (id) {
        run(id, AddressController.destroy(id));
    }
}
</script>

<template>
    <Head :title="$t('core:addresses.title')" />

    <div class="max-w-4xl space-y-8 px-4 py-6">
        <Heading
            :title="$t('core:addresses.title')"
            :description="$t('core:addresses.description')"
        />

        <section
            class="space-y-4 rounded-card border bg-card p-4 sm:p-6"
            data-test="addresses"
        >
            <Heading
                variant="small"
                :title="$t('core:addresses.list_title')"
                :description="$t('core:addresses.list_hint')"
            />
            <ul class="divide-y">
                <li
                    v-for="address in addresses"
                    :key="address.id"
                    class="space-y-2 py-3"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-3"
                    >
                        <div class="flex min-w-0 flex-wrap items-center gap-2">
                            <bdi dir="ltr" class="font-medium break-all">{{
                                address.host
                            }}</bdi>
                            <Badge v-if="address.primary">{{
                                $t('core:addresses.primary')
                            }}</Badge>
                            <Badge v-if="address.current" variant="outline">{{
                                $t('core:addresses.current')
                            }}</Badge>
                        </div>
                        <div
                            v-if="!address.primary"
                            class="flex flex-wrap gap-2"
                        >
                            <Button
                                variant="outline"
                                :disabled="busy"
                                @click="
                                    run(
                                        address.id,
                                        AddressController.primary(address.id),
                                    )
                                "
                                >{{ $t('core:addresses.make_primary') }}</Button
                            >
                            <Button
                                v-if="!address.current"
                                variant="outline"
                                :disabled="busy"
                                @click="removing = address"
                                >{{ $t('core:addresses.remove') }}</Button
                            >
                        </div>
                    </div>
                    <InputError
                        v-if="asked === address.id"
                        :message="refused"
                    />
                </li>
            </ul>
        </section>

        <section
            v-for="claim in claims"
            :key="claim.id"
            class="space-y-4 rounded-card border bg-card p-4 sm:p-6"
            :data-test="`claim-${claim.host}`"
        >
            <Heading
                variant="small"
                :title="
                    $t('core:addresses.prove_title', {
                        host: `\u2066${claim.host}\u2069`,
                    })
                "
                :description="$t('core:addresses.prove_hint')"
            />
            <ol class="list-decimal space-y-4 ps-5 text-sm">
                <li class="space-y-2">
                    <p>{{ $t('core:addresses.step_proof') }}</p>
                    <EntryValue
                        :label="$t('core:addresses.entry_name')"
                        :value="claim.entry"
                    />
                    <EntryValue
                        :label="$t('core:addresses.entry_value')"
                        :value="claim.value"
                    />
                </li>
                <li class="space-y-2">
                    <p>{{ $t('core:addresses.step_target') }}</p>
                    <EntryValue
                        :label="$t('core:addresses.target')"
                        :value="target"
                    />
                </li>
            </ol>
            <p class="text-sm text-muted-foreground">
                {{ $t('core:addresses.certificate_hint') }}
            </p>
            <InputError v-if="asked === claim.id" :message="refused" />
            <div class="flex flex-wrap gap-2">
                <Button
                    :disabled="busy"
                    @click="run(claim.id, AddressController.check(claim.id))"
                    >{{ $t('core:addresses.check') }}</Button
                >
                <Button
                    variant="outline"
                    :disabled="busy"
                    @click="removing = claim"
                    >{{ $t('core:addresses.remove') }}</Button
                >
            </div>
        </section>

        <form
            class="space-y-4 rounded-card border bg-card p-4 sm:p-6"
            data-test="enter"
            @submit.prevent="enter"
        >
            <Heading
                variant="small"
                :title="$t('core:addresses.enter_title')"
                :description="$t('core:addresses.enter_hint')"
            />
            <TextField
                v-model="form.host"
                name="host"
                :label="$t('core:addresses.host')"
                :errors="form.errors"
                autocomplete="off"
                required
            />
            <Button type="submit" :disabled="form.processing">{{
                $t('core:addresses.enter')
            }}</Button>
        </form>
    </div>

    <FormDialog
        :open="removing !== null"
        :title="$t('core:addresses.remove')"
        :description="
            $t('core:addresses.confirm_remove', {
                host: `\u2066${removing?.host ?? ''}\u2069`,
            })
        "
        :save="$t('core:addresses.remove')"
        :processing="false"
        @update:open="removing = null"
        @submit="remove"
    />
</template>
