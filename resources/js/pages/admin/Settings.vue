<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { nextTick, onMounted, ref } from 'vue';
import SettingsController from '@/actions/App/Http/Controllers/Admin/SettingsController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { t } from '@/i18n/strings';
import { handedSettings } from '@/lib/assistant';

/** One setting as declared in a settings.schema.json (App\Http\Controllers\Admin\SettingsController). */
type Value = string | number | boolean | null;
type Field = {
    name: string;
    type: 'string' | 'integer' | 'number' | 'boolean';
    label: string;
    help: string | null;
    nullable: boolean;
    nullLabel: string | null;
    value: Value;
    /** Stored encrypted; the form only learns whether one is set (S-0909). */
    secret: boolean;
    isSet: boolean;
    minimum: number | null;
    maximum: number | null;
    maxLength: number | null;
    options: { value: string | number | boolean; label: string }[] | null;
    /** Why it cannot be switched on now. */
    blocked: string | null;
};
type Group = { component: string; title: string; fields: Field[] };

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('core:admin_settings.title'),
                href: SettingsController.index(),
            },
        ],
    }),
});

const props = defineProps<{ groups: Group[] }>();

// One form per component, so saving one never sends another's values.
const forms = Object.fromEntries(
    props.groups.map((group) => [
        group.component,
        useForm(
            Object.fromEntries(
                group.fields.map((field) => [field.name, field.value ?? '']),
            ) as Record<string, Value>,
        ),
    ]),
);

/** The parts a document filled in (S-1865); saving works as always. */
const handed = ref<string[]>([]);
onMounted(async () => {
    const values = handedSettings.value;
    handedSettings.value = null;

    for (const [key, value] of Object.entries(values ?? {})) {
        const [component, name] = key.split('.');
        const field = props.groups
            .find((g) => g.component === component)
            ?.fields.find((f) => f.name === name && !f.secret);

        if (field) {
            forms[component][name] =
                field.type === 'integer' ? Number(value) : (value as Value);
            handed.value.push(component);
        }
    }

    await nextTick();
    document
        .getElementById(`settings-${handed.value[0]}`)
        ?.scrollIntoView({ block: 'start' });
});

// A secret gets an input only after "Replace"; without it the empty value keeps the stored one.
const replacing = ref<Record<string, boolean>>({});

function save({ component, fields }: Group): void {
    forms[component].put(SettingsController.update.url(component), {
        preserveScroll: true,
        // A typed secret leaves the page once it is stored.
        onSuccess: () => {
            handed.value = handed.value.filter((c) => c !== component);

            for (const { name } of fields.filter((field) => field.secret)) {
                forms[component][name] = '';
                delete replacing.value[`${component}-${name}`];
            }
        },
    });
}

const inputClass =
    'mt-1 block h-9 w-full rounded-input border border-input bg-transparent px-3 text-sm shadow-xs focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden';
</script>

<template>
    <Head :title="$t('core:admin_settings.title')" />

    <div class="space-y-10 px-4 py-6">
        <Heading
            :title="$t('core:admin_settings.title')"
            :description="$t('core:admin_settings.description')"
        />

        <nav
            v-if="groups.length > 1"
            class="top-0 z-10 -mx-4 flex flex-wrap gap-2 border-b bg-background px-4 py-3 sm:sticky"
            :aria-label="$t('core:admin_settings.parts')"
            data-test="settings-parts"
        >
            <a
                v-for="group in groups"
                :key="group.component"
                :href="`#settings-${group.component}`"
                class="inline-flex min-h-8 items-center rounded-md border px-3 text-sm hover:bg-accent pointer-coarse:min-h-10"
                >{{ group.title }}</a
            >
        </nav>

        <form
            v-for="group in groups"
            :id="`settings-${group.component}`"
            :key="group.component"
            class="max-w-2xl scroll-mt-32 space-y-6 [&_:is(input,select,textarea,button)]:scroll-mt-32"
            :data-test="`settings-${group.component}`"
            @submit.prevent="save(group)"
        >
            <Heading variant="small" :title="group.title" />
            <p
                v-if="handed.includes(group.component)"
                role="status"
                class="rounded-input border border-warning px-3 py-2 text-sm"
                data-test="settings-handed"
            >
                {{ $t('core:admin_settings.handed') }}
            </p>

            <div
                v-for="field in group.fields"
                :key="field.name"
                class="grid gap-2"
            >
                <template v-if="field.type === 'boolean'">
                    <div class="flex items-center gap-3">
                        <input
                            :id="`${group.component}-${field.name}`"
                            v-model="forms[group.component][field.name]"
                            type="checkbox"
                            class="size-4 rounded border-input"
                            :disabled="field.blocked !== null && !field.value"
                            :aria-describedby="
                                field.help
                                    ? `${group.component}-${field.name}-help`
                                    : undefined
                            "
                        />
                        <Label :for="`${group.component}-${field.name}`">{{
                            field.label
                        }}</Label>
                    </div>
                </template>
                <template v-else>
                    <Label :for="`${group.component}-${field.name}`">{{
                        field.label
                    }}</Label>
                    <select
                        v-if="field.options"
                        :id="`${group.component}-${field.name}`"
                        v-model="forms[group.component][field.name]"
                        :class="inputClass"
                        :aria-describedby="
                            field.help
                                ? `${group.component}-${field.name}-help`
                                : undefined
                        "
                    >
                        <option v-if="field.nullable" value="">
                            {{ field.nullLabel }}
                        </option>
                        <option
                            v-for="option in field.options"
                            :key="String(option.value)"
                            :value="option.value"
                        >
                            {{ option.label }}
                        </option>
                    </select>
                    <div
                        v-else-if="
                            field.secret &&
                            !replacing[`${group.component}-${field.name}`]
                        "
                        class="flex items-center gap-3"
                    >
                        <span class="text-sm">{{
                            $t(
                                field.isSet
                                    ? 'core:admin_settings.secret_is_set'
                                    : 'core:admin_settings.secret_unset',
                            )
                        }}</span>
                        <Button
                            :id="`${group.component}-${field.name}`"
                            type="button"
                            variant="outline"
                            :data-test="`replace-${group.component}-${field.name}`"
                            @click="
                                replacing[`${group.component}-${field.name}`] =
                                    true
                            "
                            >{{
                                $t('core:admin_settings.secret_replace')
                            }}</Button
                        >
                    </div>
                    <Input
                        v-else
                        :id="`${group.component}-${field.name}`"
                        v-model="
                            forms[group.component][field.name] as
                                string | number
                        "
                        :type="
                            field.secret
                                ? 'password'
                                : field.type === 'string'
                                  ? 'text'
                                  : 'number'
                        "
                        :autocomplete="
                            field.secret ? 'new-password' : undefined
                        "
                        :placeholder="
                            field.secret && field.isSet
                                ? $t('core:admin_settings.secret_set')
                                : undefined
                        "
                        :min="field.minimum ?? undefined"
                        :max="field.maximum ?? undefined"
                        :maxlength="field.maxLength ?? undefined"
                        :aria-describedby="
                            field.help
                                ? `${group.component}-${field.name}-help`
                                : undefined
                        "
                    />
                </template>
                <p
                    v-if="field.help"
                    :id="`${group.component}-${field.name}-help`"
                    class="text-sm text-muted-foreground"
                >
                    {{ field.help }}
                    <template v-if="field.blocked">{{
                        field.blocked
                    }}</template>
                </p>
                <InputError
                    :message="forms[group.component].errors[field.name]"
                />
            </div>

            <Button
                type="submit"
                :disabled="forms[group.component].processing"
                :data-test="`save-settings-${group.component}`"
                >{{ $t('core:common.save') }}</Button
            >
        </form>
    </div>
</template>
