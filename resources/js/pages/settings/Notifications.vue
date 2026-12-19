<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import NotificationSettingsController from '@/actions/App/Http/Controllers/Settings/NotificationSettingsController';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { t } from '@/i18n/strings';

type Frequency = 'instant' | 'digest' | 'off';
type Type = {
    type: string;
    label: string;
    mandatory: boolean;
    mail: boolean;
    frequency: Frequency;
};

const frequencies: Frequency[] = ['instant', 'digest', 'off'];

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('core:notifications.settings.title'),
                href: NotificationSettingsController.edit(),
            },
        ],
    }),
});

const props = defineProps<{ types: Type[]; emailEnabled: boolean }>();

// Security notices are always sent at once: shown once as a fact, not as a row of controls.
const always = computed(() => props.types.filter((type) => type.mandatory));
const optional = computed(() => props.types.filter((type) => !type.mandatory));

const form = useForm({
    frequency: Object.fromEntries(
        props.types.map((type) => [type.type, type.frequency]),
    ) as Record<string, Frequency>,
});

function save(): void {
    form.put(NotificationSettingsController.update.url(), {
        preserveScroll: true,
    });
}
</script>

<template>
    <Head :title="$t('core:notifications.settings.title')" />

    <h1 class="sr-only">{{ $t('core:notifications.settings.title') }}</h1>

    <form class="space-y-6" @submit.prevent="save">
        <Heading
            variant="small"
            :title="$t('core:notifications.settings.title')"
            :description="$t('core:notifications.settings.description')"
        />

        <p v-if="!emailEnabled" class="text-sm text-muted-foreground">
            {{ $t('core:notifications.settings.organization_off') }}
        </p>

        <section
            v-if="always.length > 0"
            class="space-y-2"
            data-test="notifications-always"
        >
            <h2 class="text-sm font-medium">
                {{ $t('core:notifications.settings.always') }}
            </h2>
            <p class="text-sm text-muted-foreground">
                {{ $t('core:notifications.settings.mandatory') }}
            </p>
            <ul class="divide-y rounded-lg border">
                <li
                    v-for="type in always"
                    :key="type.type"
                    class="flex items-center justify-between gap-4 px-4 py-3"
                >
                    <span class="text-sm font-medium">{{ type.label }}</span>
                    <span
                        class="text-sm whitespace-nowrap text-muted-foreground"
                        :data-test="`mail-${type.type}`"
                        >{{
                            $t('core:notifications.settings.frequency.instant')
                        }}</span
                    >
                </li>
            </ul>
        </section>

        <section v-if="optional.length > 0" class="space-y-2">
            <div class="flex justify-end px-4">
                <span
                    class="w-40 text-xs font-medium whitespace-nowrap text-muted-foreground"
                    >{{ $t('core:notifications.settings.email_label') }}</span
                >
            </div>
            <ul class="divide-y rounded-lg border">
                <li
                    v-for="type in optional"
                    :key="type.type"
                    class="flex items-center justify-between gap-4 px-4 py-3"
                >
                    <Label :for="`mail-${type.type}`">{{ type.label }}</Label>
                    <select
                        :id="`mail-${type.type}`"
                        v-model="form.frequency[type.type]"
                        class="block h-9 w-40 shrink-0 rounded-input border border-input bg-transparent px-3 text-base shadow-xs focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden disabled:cursor-not-allowed disabled:text-muted-foreground md:text-sm pointer-coarse:h-10"
                        :disabled="!emailEnabled"
                        :aria-label="`${type.label}: ${$t('core:notifications.settings.email_label')}`"
                        :data-test="`mail-${type.type}`"
                    >
                        <option
                            v-for="frequency in frequencies"
                            :key="frequency"
                            :value="frequency"
                        >
                            {{
                                $t(
                                    `core:notifications.settings.frequency.${frequency}`,
                                )
                            }}
                        </option>
                    </select>
                </li>
            </ul>
        </section>

        <p class="text-sm text-muted-foreground">
            {{ $t('core:notifications.settings.digest_hint') }}
        </p>

        <Button type="submit" :disabled="form.processing">{{
            $t('core:common.save')
        }}</Button>
    </form>
</template>
