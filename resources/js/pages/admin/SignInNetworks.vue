<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import SignInNetworkController from '@/actions/App/Http/Controllers/Admin/SignInNetworkController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import TextField from '@/components/TextField.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { t } from '@/i18n/strings';

type Row = { network: string; name: string };

const props = defineProps<{
    networks: Row[];
    /** The address this browser comes from, as the server sees it. */
    own: string;
    /** What to enter for it: over IPv6 the network, as the address changes. */
    suggested: string;
    /** A proxy stands between and hides the addresses. */
    hidden: boolean;
    /** The own address is one of an internal network. */
    internal: boolean;
    /** The operator switched the lists off. */
    off: boolean;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('core:sign_in_networks.title'),
                href: SignInNetworkController.index(),
            },
        ],
    }),
});

const form = useForm<{ networks: Row[]; internal: boolean }>({
    networks: props.networks.map((row) => ({ ...row })),
    internal: false,
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

function save(): void {
    form.put(SignInNetworkController.update.url(), { preserveScroll: true });
}
</script>

<template>
    <Head :title="$t('core:sign_in_networks.title')" />

    <div class="max-w-4xl space-y-8 px-4 py-6">
        <Heading
            :title="$t('core:sign_in_networks.title')"
            :description="$t('core:sign_in_networks.description')"
        />

        <Alert v-if="off" data-test="off">
            <AlertDescription>{{
                $t('core:sign_in_networks.off')
            }}</AlertDescription>
        </Alert>
        <Alert v-if="hidden" variant="destructive" data-test="hidden">
            <AlertDescription>{{
                $t('core:sign_in_networks.proxy')
            }}</AlertDescription>
        </Alert>

        <form
            class="space-y-6 rounded-card border bg-card p-4 sm:p-6"
            @submit.prevent="save"
        >
            <p class="text-sm" data-test="own">
                {{ $t('core:sign_in_networks.own') }}
                <bdi dir="ltr" class="font-medium tabular-nums">{{ own }}</bdi>
            </p>
            <p
                v-if="suggested !== own"
                class="text-sm text-muted-foreground"
                data-test="own-v6"
            >
                {{ $t('core:sign_in_networks.own_v6', { network: suggested }) }}
            </p>

            <p
                v-if="form.networks.length === 0"
                class="text-sm text-muted-foreground"
                data-test="everywhere"
            >
                {{ $t('core:sign_in_networks.everywhere') }}
            </p>
            <ul v-else class="space-y-4">
                <li
                    v-for="(row, i) in form.networks"
                    :key="i"
                    class="grid items-start gap-3 sm:grid-cols-[1fr_1fr_auto]"
                >
                    <TextField
                        v-model="row.network"
                        :name="`networks.${i}.network`"
                        :label="$t('core:sign_in_networks.network')"
                        :hint="$t('core:sign_in_networks.network_hint')"
                        :errors
                        :maxlength="50"
                        required
                        autocomplete="off"
                    />
                    <TextField
                        v-model="row.name"
                        :name="`networks.${i}.name`"
                        :label="$t('core:sign_in_networks.name')"
                        :errors
                        :maxlength="100"
                        required
                        autocomplete="off"
                    />
                    <Button
                        type="button"
                        variant="outline"
                        class="sm:mt-6"
                        :aria-label="
                            $t('core:sign_in_networks.remove_one', {
                                name: row.name || row.network || i + 1,
                            })
                        "
                        @click="form.networks.splice(i, 1)"
                        >{{ $t('core:addresses.remove') }}</Button
                    >
                </li>
            </ul>
            <div
                v-if="internal && !hidden && form.networks.length > 0"
                class="flex items-start gap-3"
                data-test="internal"
            >
                <Checkbox
                    id="internal"
                    v-model="form.internal"
                    class="mt-0.5"
                    aria-describedby="internal-help"
                />
                <div class="text-sm">
                    <label for="internal" class="font-medium">{{
                        $t('core:sign_in_networks.internal')
                    }}</label>
                    <p id="internal-help" class="text-muted-foreground">
                        {{ $t('core:sign_in_networks.internal_help') }}
                    </p>
                </div>
            </div>
            <InputError :message="errors.networks" />

            <div class="flex flex-wrap gap-2">
                <Button type="submit" :disabled="form.processing">{{
                    $t('core:sign_in_networks.save')
                }}</Button>
                <Button
                    type="button"
                    variant="outline"
                    data-test="add"
                    @click="
                        form.networks.push({
                            network:
                                form.networks.length === 0 ? suggested : '',
                            name: '',
                        })
                    "
                    >{{ $t('core:sign_in_networks.add') }}</Button
                >
            </div>
            <p class="text-sm text-muted-foreground">
                {{ $t('core:sign_in_networks.who') }}
            </p>
        </form>
    </div>
</template>
