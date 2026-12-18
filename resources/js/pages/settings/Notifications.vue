<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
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

        <ul class="divide-y rounded-lg border">
            <li
                v-for="type in types"
                :key="type.type"
                class="flex items-center justify-between gap-4 px-4 py-3"
            >
                <div class="space-y-1">
                    <Label :for="`mail-${type.type}`">{{ type.label }}</Label>
                    <p
                        v-if="type.mandatory"
                        class="text-xs text-muted-foreground"
                    >
                        {{ $t('core:notifications.settings.mandatory') }}
                    </p>
                </div>
                <select
                    :id="`mail-${type.type}`"
                    v-model="form.frequency[type.type]"
                    class="block h-9 min-w-36 rounded-input border border-input bg-transparent px-3 text-sm shadow-xs focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden disabled:opacity-50 pointer-coarse:h-10"
                    :disabled="type.mandatory || !emailEnabled"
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

        <p class="text-sm text-muted-foreground">
            {{ $t('core:notifications.settings.digest_hint') }}
        </p>

        <Button type="submit" :disabled="form.processing">{{
            $t('core:common.save')
        }}</Button>
    </form>
</template>
