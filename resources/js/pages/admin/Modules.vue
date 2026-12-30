<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import ModuleController from '@/actions/App/Http/Controllers/Admin/ModuleController';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';

type Module = {
    key: string;
    name: string;
    description: string | null;
    enabled: boolean;
    licensed: boolean;
    /** What switching on brings along, the module itself last. */
    plan: string[];
    /** Enabled modules that still need this one. */
    needed_by: string[];
    /** What it concerns when it is switched off. */
    leaving: string[];
};

const props = defineProps<{ modules: Module[] }>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('core:modules.title'), href: ModuleController.index() },
        ],
    }),
});

const names = computed(
    () => new Map(props.modules.map((m) => [m.key, t(m.name)])),
);
const list = (keys: string[]) =>
    keys.map((k) => names.value.get(k) ?? k).join(', ');

const switching = useForm({});
const errors = computed(
    () => switching.errors as Record<string, string | undefined>,
);

function enable(m: Module): void {
    switching.post(ModuleController.enable.url(m.key), {
        preserveScroll: true,
    });
}

// Switching off is asked once (BL-071): screens disappear for everybody.
const leaving = ref<Module | null>(null);
const asking = ref(false);

function askDisable(m: Module): void {
    leaving.value = m;
    asking.value = true;
}

function disable(): void {
    if (leaving.value) {
        switching.post(ModuleController.disable.url(leaving.value.key), {
            preserveScroll: true,
            onFinish: () => (asking.value = false),
        });
    }
}
</script>

<template>
    <Head :title="$t('core:modules.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('core:modules.title')"
            :description="$t('core:modules.description')"
        />
        <InputError :message="errors.module" />
        <ul class="divide-y rounded-lg border">
            <li
                v-for="m in modules"
                :key="m.key"
                class="flex flex-wrap items-start justify-between gap-4 px-4 py-3"
                :data-test="`module-${m.key}`"
            >
                <div class="space-y-1">
                    <p class="font-medium">
                        {{ $t(m.name) }}
                        <Badge
                            :variant="m.enabled ? 'secondary' : 'outline'"
                            class="ms-2"
                            >{{
                                m.enabled
                                    ? $t('core:modules.on')
                                    : $t('core:modules.off')
                            }}</Badge
                        >
                    </p>
                    <p
                        v-if="m.description"
                        class="text-sm text-muted-foreground"
                    >
                        {{ $t(m.description) }}
                    </p>
                    <p
                        v-if="!m.enabled && m.plan.length > 1"
                        class="text-sm text-muted-foreground"
                    >
                        {{
                            $t('core:modules.also', {
                                modules: list(m.plan.slice(0, -1)),
                            })
                        }}
                    </p>
                    <p
                        v-if="m.enabled && m.needed_by.length > 0"
                        class="text-sm text-muted-foreground"
                    >
                        {{
                            $t('core:modules.needed_by', {
                                modules: list(m.needed_by),
                            })
                        }}
                    </p>
                </div>
                <div>
                    <span
                        v-if="!m.licensed && !m.enabled"
                        class="text-sm text-muted-foreground"
                        >{{ $t('core:modules.unlicensed') }}</span
                    >
                    <Button
                        v-else-if="!m.enabled"
                        size="sm"
                        :disabled="switching.processing"
                        :data-test="`enable-${m.key}`"
                        @click="enable(m)"
                        >{{ $t('core:modules.enable') }}</Button
                    >
                    <Button
                        v-else
                        size="sm"
                        variant="outline"
                        :disabled="
                            switching.processing || m.needed_by.length > 0
                        "
                        :data-test="`disable-${m.key}`"
                        @click="askDisable(m)"
                        >{{ $t('core:modules.disable') }}</Button
                    >
                </div>
            </li>
        </ul>
    </div>
    <FormDialog
        v-model:open="asking"
        :title="$t('core:modules.disable_title')"
        :save="$t('core:modules.disable')"
        :processing="switching.processing"
        @submit="disable"
    >
        <p class="text-sm">{{ $t('core:modules.disable_text') }}</p>
        <p
            v-for="note in leaving?.leaving ?? []"
            :key="note"
            class="text-sm font-medium"
            data-test="leaving"
        >
            {{ note }}
        </p>
    </FormDialog>
</template>
