<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { ShieldCheck } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import PreviewController from '@/actions/App/Http/Controllers/Admin/PreviewController';
import RoleController from '@/actions/App/Http/Controllers/Admin/RoleController';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import TextareaField from '@/components/TextareaField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { t } from '@/i18n/strings';
import { toggleRight } from '@/lib/rights';
import type { Right, RightGroup, RoleRow } from '@/lib/rights';

const props = defineProps<{
    role: RoleRow;
    roles: RoleRow[];
    groups: RightGroup[];
}>();

defineOptions({
    layout: (page: { role: RoleRow }) => ({
        breadcrumbs: [
            {
                title: t('core:roles_page.title'),
                href: RoleController.index(),
            },
            { title: page.role.name, href: RoleController.show(page.role.id) },
        ],
    }),
});

// A role in projects can only have rights that make sense there.
const shown = computed(() =>
    props.groups
        .map((g) => ({
            ...g,
            rights: g.rights.filter(
                (r) =>
                    !props.role.project ||
                    r.project ||
                    props.role.rights.includes(r.key),
            ),
        }))
        .filter((g) => g.rights.length > 0),
);
const rights = computed(() => shown.value.flatMap((g) => g.rights));

const look = () => router.post(PreviewController.role.url(props.role.id));

const chosen = ref<string[]>([]);
const twoFactor = ref(false);
const form = useForm({
    name: '',
    description: '',
    two_factor: false,
    give: [] as string[],
    take: [] as string[],
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

// What the server says now is where the changes start, also after a save.
watch(
    () => props.role,
    (role) => {
        chosen.value = [...role.rights];
        twoFactor.value = role.two_factor;
        form.name = role.name;
        form.description = role.description;
    },
    { immediate: true },
);

const given = computed(() =>
    rights.value.filter(
        (r) =>
            chosen.value.includes(r.key) && !props.role.rights.includes(r.key),
    ),
);
const taken = computed(() =>
    rights.value.filter(
        (r) =>
            !chosen.value.includes(r.key) && props.role.rights.includes(r.key),
    ),
);
const twoFactorFixed = computed(
    () =>
        props.role.two_factor_fixed ||
        rights.value.some((r) => r.two_factor && chosen.value.includes(r.key)),
);
const textChanged = computed(
    () =>
        props.role.own &&
        (form.name !== props.role.name ||
            form.description !== props.role.description),
);
const changed = computed(
    () =>
        given.value.length + taken.value.length > 0 ||
        textChanged.value ||
        twoFactor.value !== props.role.two_factor,
);
const becomesFull = computed(
    () =>
        !props.role.full &&
        !props.role.project &&
        given.value.some((r) => !r.light),
);
const names = (list: Right[]): string => list.map((r) => r.name).join(', ');

function toggle(right: Right, on: boolean): void {
    chosen.value = toggleRight(chosen.value, rights.value, right.key, on);
}

/** The other roles that open the same money. */
function alsoWith(right: Right): string {
    const roles = props.roles
        .filter((r) => r.id !== props.role.id && r.rights.includes(right.key))
        .map((r) => r.name);

    return roles.length > 0
        ? t('core:roles_page.held_by', { roles: roles.join(', ') })
        : t('core:roles_page.held_by_nobody');
}

function save(): void {
    form.transform((data) => ({
        ...(textChanged.value
            ? { name: data.name, description: data.description }
            : {}),
        ...(twoFactor.value !== props.role.two_factor && !twoFactorFixed.value
            ? { two_factor: twoFactor.value }
            : {}),
        give: given.value.map((r) => r.key),
        take: taken.value.map((r) => r.key),
    })).patch(
        props.role.project
            ? RoleController.updateProjectRole.url(props.role.id)
            : RoleController.update.url(props.role.id),
        { preserveScroll: true },
    );
}

const copying = ref(false);
const copy = useForm({ from: '', name: '' });

function askCopy(): void {
    copy.clearErrors();
    copy.from = props.role.id;
    copy.name = '';
    copying.value = true;
}

const deleting = ref(false);
const deletion = useForm({});
</script>

<template>
    <Head :title="role.name" />

    <div class="space-y-6 px-4 py-6">
        <div
            class="flex flex-wrap items-start justify-between gap-4 [&>header]:mb-0"
        >
            <Heading :title="role.name" :description="role.description" />
            <div
                v-if="!role.project && !role.portal && role.change"
                class="flex flex-wrap gap-2"
            >
                <Button
                    v-if="!role.project"
                    variant="outline"
                    data-test="preview-role"
                    @click="look"
                    >{{ $t('core:preview.start') }}</Button
                >
                <Button
                    variant="outline"
                    data-test="copy-role"
                    @click="askCopy"
                    >{{ $t('core:roles_page.copy') }}</Button
                >
                <Button
                    v-if="role.own"
                    variant="outline"
                    class="text-destructive"
                    data-test="delete-role"
                    @click="deleting = true"
                    >{{ $t('core:roles_page.delete') }}</Button
                >
            </div>
        </div>
        <div class="flex flex-wrap items-center gap-2 text-sm">
            <Badge v-if="role.own" variant="secondary">{{
                $t('core:roles_page.own')
            }}</Badge>
            <Badge v-if="role.two_factor" variant="outline"
                ><ShieldCheck aria-hidden="true" />{{
                    $t('core:roles_page.second_factor')
                }}</Badge
            >
            <Badge v-if="!role.portal && !role.project" variant="outline">{{
                $t(role.full ? 'core:roles_page.full' : 'core:roles_page.light')
            }}</Badge>
            <span class="text-muted-foreground">{{
                role.project
                    ? $t('core:roles_page.in_projects_help')
                    : $t('core:roles_page.people', { count: role.people })
            }}</span>
        </div>

        <p
            v-if="role.portal || !role.change"
            class="rounded-lg border bg-muted/50 px-4 py-3 text-sm"
            data-test="role-locked"
        >
            {{
                $t(
                    role.portal
                        ? 'core:roles_page.portal'
                        : 'core:roles_page.locked',
                )
            }}
        </p>

        <form v-if="!role.portal" class="space-y-6" @submit.prevent="save">
            <div v-if="role.own && role.change" class="max-w-xl space-y-4">
                <TextField
                    v-model="form.name"
                    name="name"
                    :label="$t('core:roles_page.name')"
                    :errors="errors"
                    required
                />
                <TextareaField
                    v-model="form.description"
                    name="description"
                    :label="$t('core:roles_page.purpose')"
                    :errors="errors"
                    :rows="2"
                    :maxlength="500"
                />
            </div>
            <div v-if="!role.project" class="flex items-start gap-3">
                <Checkbox
                    id="two-factor"
                    class="mt-0.5"
                    :model-value="twoFactorFixed || twoFactor"
                    :disabled="twoFactorFixed || !role.change"
                    @update:model-value="twoFactor = $event === true"
                />
                <label for="two-factor" class="text-sm">
                    <span class="block font-medium">{{
                        $t('core:roles_page.two_factor')
                    }}</span>
                    <span
                        v-if="twoFactorFixed"
                        class="block text-muted-foreground"
                        >{{ $t('core:roles_page.two_factor_fixed') }}</span
                    >
                </label>
            </div>

            <fieldset
                v-for="group in shown"
                :key="group.key"
                class="rounded-lg border"
                :data-test="`rights-${group.key}`"
            >
                <legend class="sr-only">{{ group.name }}</legend>
                <div class="border-b bg-muted/50 px-4 py-2">
                    <h2 class="text-sm font-medium" aria-hidden="true">
                        {{ group.name }}
                    </h2>
                    <p
                        v-if="group.key === 'money'"
                        class="text-sm text-muted-foreground"
                    >
                        {{ $t('core:roles_page.group_money_help') }}
                    </p>
                </div>
                <ul class="divide-y">
                    <li
                        v-for="right in group.rights"
                        :key="right.key"
                        class="flex items-start gap-3 px-4 py-3"
                    >
                        <Checkbox
                            :id="right.key"
                            class="mt-0.5"
                            :model-value="chosen.includes(right.key)"
                            :disabled="!role.change || !right.allowed"
                            :aria-describedby="`${right.key}-help`"
                            @update:model-value="toggle(right, $event === true)"
                        />
                        <div class="min-w-0 flex-1 text-sm">
                            <span class="flex flex-wrap items-center gap-2">
                                <label :for="right.key" class="font-medium">{{
                                    right.name
                                }}</label>
                                <Badge
                                    v-if="right.risk !== 'none'"
                                    variant="outline"
                                    >{{
                                        $t(`core:roles_page.risk.${right.risk}`)
                                    }}</Badge
                                >
                            </span>
                            <span
                                :id="`${right.key}-help`"
                                class="block text-muted-foreground"
                                >{{ right.help
                                }}<template v-if="right.sensitive">
                                    <br />{{ alsoWith(right) }}</template
                                ><template v-if="role.change && !right.allowed">
                                    <br />{{
                                        $t('core:roles_page.not_allowed')
                                    }}</template
                                ></span
                            >
                        </div>
                    </li>
                </ul>
            </fieldset>

            <div
                v-if="role.change"
                class="sticky bottom-0 z-10 space-y-2 border-t bg-background py-3"
                data-test="role-changes"
            >
                <div class="space-y-1 text-sm" aria-live="polite">
                    <p v-if="given.length > 0">
                        {{
                            $t('core:roles_page.given', {
                                rights: names(given),
                            })
                        }}
                    </p>
                    <p v-if="taken.length > 0">
                        {{
                            $t('core:roles_page.taken', {
                                rights: names(taken),
                            })
                        }}
                    </p>
                    <p v-if="becomesFull" class="text-muted-foreground">
                        {{ $t('core:roles_page.full_hint') }}
                    </p>
                </div>
                <InputError :message="errors.give ?? errors.take" />
                <Button
                    type="submit"
                    :disabled="!changed || form.processing"
                    data-test="save-role"
                    >{{ $t('core:roles_page.save') }}</Button
                >
            </div>
        </form>
    </div>

    <FormDialog
        v-model:open="copying"
        :title="$t('core:roles_page.copy_title', { name: role.name })"
        :description="$t('core:roles_page.copy_help')"
        :save="$t('core:roles_page.copy')"
        :processing="copy.processing"
        @submit="
            copy.post(RoleController.store.url(), {
                onSuccess: () => (copying = false),
            })
        "
    >
        <TextField
            v-model="copy.name"
            name="name"
            :label="$t('core:roles_page.name')"
            :errors="copy.errors"
            required
        />
    </FormDialog>

    <FormDialog
        v-model:open="deleting"
        :title="$t('core:roles_page.delete_title', { name: role.name })"
        :description="$t('core:roles_page.delete_help')"
        :save="$t('core:roles_page.delete')"
        :processing="deletion.processing"
        @submit="
            deletion.delete(RoleController.destroy.url(role.id), {
                onSuccess: () => (deleting = false),
            })
        "
    >
        <InputError
            :message="
                (deletion.errors as Record<string, string | undefined>).role
            "
        />
    </FormDialog>
</template>
