<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { Lock, Plus } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import AuditController from '@/actions/App/Http/Controllers/Admin/AuditController';
import PersonDataController from '@/actions/App/Http/Controllers/Admin/PersonDataController';
import PreviewController from '@/actions/App/Http/Controllers/Admin/PreviewController';
import ContactDataController from '@/actions/App/Http/Controllers/Admin/ContactDataController';
import UserController from '@/actions/App/Http/Controllers/Admin/UserController';
import UserTwoFactorController from '@/actions/App/Http/Controllers/Admin/UserTwoFactorController';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import InvitationChoice from '@/components/InvitationChoice.vue';
import PeopleListDialog from '@/components/PeopleListDialog.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import type { Chosen, Offer } from '@/types/invitation';

type Person = {
    id: string;
    name: string;
    email: string;
    type: string;
    two_factor: boolean;
    /** Opens the account without password and code. */
    passkeys: boolean;
    portal: boolean;
    active: boolean;
    /** The name was removed after the person left (S-1766). */
    anonymous: boolean;
    /** Seconds left of a sign-in lock after failed attempts; 0 when none. */
    locked_seconds: number;
    /** An invitation that was not used yet (BL-071). */
    invitation_open: boolean;
    /** Last sign-in from the audit log, UTC; null when never. */
    last_login: string | null;
    roles: string[];
    /** Links of modules, such as the hourly rate (BL-071). */
    links: { label: string; href: string }[];
};

const props = defineProps<{
    users: { data: Person[] };
    roles: { value: string; text: string; own: boolean; allowed: boolean }[];
    /** What modules add to an invitation, by field, such as the projects (S-1789); asked for when its window opens. */
    choices?: Record<string, Offer>;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('core:users.title'), href: UserController.index() },
        ],
    }),
});

// Sign-ins of a person in the audit log, for those who may read it.
const page = usePage();
const mayAudit = computed(() =>
    (page.props.auth.permissions ?? []).includes('core.audit.view'),
);
const mayLook = computed(() =>
    usePage().props.auth.permissions.includes('core.roles.manage'),
);
const mayData = computed(() =>
    (page.props.auth.permissions ?? []).includes('core.data_requests.manage'),
);

const open = ref(false);
/** Many people from a file (S-1801). */
const listing = ref(false);
const person = ref<Person | null>(null);
const form = useForm({ name: '', email: '', roles: [] as string[] });
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
const roleName = computed(
    () => new Map(props.roles.map((r) => [r.value, r.text])),
);

const chosen = ref<Record<string, Chosen[]>>({});
// Kept here: the page that brings a refusal comes without them.
const offers = ref<Record<string, Offer>>({});
watch(
    () => props.choices,
    (given) => {
        if (given) {
            offers.value = given;
        }
    },
);

function show(who: Person | null): void {
    person.value = who;
    form.clearErrors();
    form.name = who?.name ?? '';
    form.email = who?.email ?? '';
    form.roles = [...(who?.roles ?? [])];
    chosen.value = {};
    open.value = true;

    if (who === null) {
        router.reload({ only: ['choices'] });
    }
}

// A leaver (BL-033): asked once, then signed out everywhere.
const leaver = ref<Person | null>(null);
const leaving = ref(false);
const deactivation = useForm({});

function askDeactivate(who: Person): void {
    leaver.value = who;
    leaving.value = true;
}

function deactivate(): void {
    if (leaver.value) {
        deactivation.post(UserController.deactivate.url(leaver.value.id), {
            preserveScroll: true,
            onSuccess: () => (leaving.value = false),
        });
    }
}

function reactivate(who: Person): void {
    deactivation.post(UserController.reactivate.url(who.id), {
        preserveScroll: true,
    });
}

// A sign-in lock after failed attempts (BL-005): lifted at once, audited.
const unlocking = useForm({});

function unlock(who: Person): void {
    unlocking.post(UserController.unlock.url(who.id), { preserveScroll: true });
}

// A new invitation of 7 days for a person who has not set a password yet (BL-071).
const inviting = useForm({});

function reinvite(who: Person): void {
    inviting.post(UserController.reinvite.url(who.id), {
        preserveScroll: true,
    });
}

// A link to set a new password; nobody sees the password (QA-61).
const linking = useForm({});

function passwordLink(who: Person): void {
    linking.post(UserController.passwordLink.url(who.id), {
        preserveScroll: true,
    });
}

// A temporary password, handed over in person (QA-62); the person chooses
// their own at the first sign-in.
const settingFor = ref<Person | null>(null);
const setting = ref(false);
const passwordForm = useForm({ password: '', password_confirmation: '' });

function askSetPassword(who: Person): void {
    settingFor.value = who;
    passwordForm.reset();
    passwordForm.clearErrors();
    setting.value = true;
}

function setPassword(): void {
    if (settingFor.value) {
        passwordForm.post(UserController.setPassword.url(settingFor.value.id), {
            preserveScroll: true,
            onSuccess: () => {
                setting.value = false;
                passwordForm.reset();
            },
        });
    }
}

// Reset two-factor (QA-63), for a lost phone: the person is signed out
// everywhere, told by mail, and sets it up again at the next sign-in.
const resetFor = ref<Person | null>(null);
const resettingTwoFactor = ref(false);
const twoFactorReset = useForm({});

function askResetTwoFactor(who: Person): void {
    resetFor.value = who;
    resettingTwoFactor.value = true;
}

function resetTwoFactor(): void {
    if (resetFor.value) {
        twoFactorReset.delete(
            UserTwoFactorController.destroy.url(resetFor.value.id),
            {
                preserveScroll: true,
                onSuccess: () => (resettingTwoFactor.value = false),
            },
        );
    }
}

// Delete, asked once (QA-61); refused for a person with booked data.
const doomed = ref<Person | null>(null);
const deleting = ref(false);
const deletion = useForm({});

function askDelete(who: Person): void {
    doomed.value = who;
    deletion.clearErrors();
    deleting.value = true;
}

function destroy(): void {
    if (doomed.value) {
        deletion.delete(UserController.destroy.url(doomed.value.id), {
            preserveScroll: true,
            onSuccess: () => (deleting.value = false),
        });
    }
}

function submit(): void {
    const then = {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    };

    if (person.value) {
        form.transform((data) => data).put(
            UserController.update.url(person.value.id),
            then,
        );
    } else {
        form.transform((data) => ({ ...data, ...chosen.value })).post(
            UserController.store.url(),
            then,
        );
    }
}
</script>

<template>
    <Head :title="$t('core:users.title')" />

    <div class="space-y-6 px-4 py-6">
        <div
            class="flex flex-wrap items-start justify-between gap-4 [&>header]:mb-0"
        >
            <Heading
                :title="$t('core:users.title')"
                :description="$t('core:users.description')"
            />
            <div class="flex flex-wrap gap-2">
                <Button v-if="mayData" variant="outline" as-child>
                    <Link
                        :href="ContactDataController.show()"
                        data-test="outside-person"
                        >{{ $t('core:privacy.contact.title') }}</Link
                    >
                </Button>
                <Button
                    variant="outline"
                    data-test="invite-list"
                    @click="listing = true"
                    >{{ $t('core:users.list') }}</Button
                >
                <Button data-test="invite" @click="show(null)"
                    ><Plus class="size-4" />{{
                        $t('core:users.invite')
                    }}</Button
                >
            </div>
        </div>
        <div class="relative overflow-x-auto rounded-lg border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            scope="col"
                            class="px-4 py-2 text-start font-medium"
                        >
                            {{ $t('core:users.name') }}
                        </th>
                        <th
                            scope="col"
                            class="px-4 py-2 text-start font-medium"
                        >
                            {{ $t('core:users.roles') }}
                        </th>
                        <th
                            scope="col"
                            class="px-4 py-2 text-start font-medium"
                        >
                            {{ $t('core:users.two_factor') }}
                        </th>
                        <th
                            scope="col"
                            class="px-4 py-2 text-start font-medium"
                        >
                            {{ $t('core:users.last_login') }}
                        </th>
                        <th scope="col">
                            <span class="sr-only">{{
                                $t('core:users.edit_roles')
                            }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="u in users.data" :key="u.id" class="border-t">
                        <td class="px-4 py-2">
                            <bdi class="block font-medium">{{
                                u.name
                            }}</bdi><bdi class="text-muted-foreground">{{
                                u.email
                            }}</bdi>
                            <Badge
                                v-if="!u.active"
                                variant="outline"
                                class="ms-2"
                                >{{
                                    $t(
                                        u.anonymous
                                            ? 'core:users.anonymous'
                                            : 'core:users.inactive',
                                    )
                                }}</Badge
                            >
                            <Badge
                                v-if="u.locked_seconds > 0"
                                variant="outline"
                                class="ms-2 border-destructive/40 text-destructive tabular-nums"
                                :title="$t('core:users.locked_hint')"
                                data-test="user-locked"
                                ><Lock class="size-3" aria-hidden="true" />{{
                                    $t('core:users.locked', {
                                        minutes: Math.ceil(
                                            u.locked_seconds / 60,
                                        ),
                                    })
                                }}</Badge
                            >
                        </td>
                        <td class="space-x-1 px-4 py-2 rtl:space-x-reverse">
                            <Badge
                                v-for="r in u.roles"
                                :key="r"
                                variant="secondary"
                                >{{ roleName.get(r) ?? '' }}</Badge
                            >
                        </td>
                        <td class="px-4 py-2">
                            {{
                                u.two_factor
                                    ? $t('core:users.on')
                                    : $t('core:users.off')
                            }}
                        </td>
                        <td class="px-4 py-2" data-test="last-login">
                            <bdi v-if="u.last_login">{{
                                formatDateTime(u.last_login)
                            }}</bdi>
                            <span v-else class="text-muted-foreground">{{
                                $t('core:users.never')
                            }}</span>
                            <Link
                                v-if="mayAudit"
                                :href="
                                    AuditController.index({
                                        query: {
                                            actor: u.id,
                                            action: 'auth.login',
                                        },
                                    })
                                "
                                class="ms-2 text-xs underline"
                                data-test="sign-ins"
                                >{{ $t('core:users.sign_ins') }}</Link
                            >
                        </td>
                        <td class="px-4 py-2 text-end">
                            <Button
                                v-if="u.locked_seconds > 0"
                                size="sm"
                                variant="outline"
                                :disabled="unlocking.processing"
                                data-test="unlock"
                                @click="unlock(u)"
                                >{{ $t('core:users.unlock') }}</Button
                            >
                            <Button
                                v-if="u.invitation_open && u.active"
                                size="sm"
                                variant="outline"
                                :disabled="inviting.processing"
                                data-test="reinvite"
                                @click="reinvite(u)"
                                >{{ $t('core:users.invite_again') }}</Button
                            >
                            <Button
                                v-for="l in u.links"
                                :key="l.href"
                                as-child
                                size="sm"
                                variant="ghost"
                                data-test="user-link"
                                ><Link :href="l.href">{{
                                    $t(l.label)
                                }}</Link></Button
                            >
                            <Button
                                v-if="
                                    !u.portal &&
                                    !u.anonymous &&
                                    u.id !== $page.props.auth.user.id
                                "
                                size="sm"
                                variant="ghost"
                                @click="show(u)"
                                >{{ $t('core:users.edit_roles') }}</Button
                            >
                            <Button
                                v-if="
                                    u.active &&
                                    !u.portal &&
                                    !u.invitation_open &&
                                    u.id !== $page.props.auth.user.id
                                "
                                size="sm"
                                variant="ghost"
                                :disabled="linking.processing"
                                data-test="password-link"
                                @click="passwordLink(u)"
                                >{{ $t('core:users.password_link') }}</Button
                            >
                            <Button
                                v-if="
                                    u.active &&
                                    !u.portal &&
                                    u.id !== $page.props.auth.user.id
                                "
                                size="sm"
                                variant="ghost"
                                data-test="set-password"
                                @click="askSetPassword(u)"
                                >{{ $t('core:users.set_password') }}</Button
                            >
                            <Button
                                v-if="
                                    (u.two_factor || u.passkeys) &&
                                    u.id !== $page.props.auth.user.id
                                "
                                size="sm"
                                variant="ghost"
                                data-test="reset-two-factor"
                                @click="askResetTwoFactor(u)"
                                >{{
                                    u.two_factor
                                        ? $t('core:users.reset_two_factor')
                                        : $t('core:users.remove_passkeys')
                                }}</Button
                            >
                            <Button
                                v-if="
                                    mayLook &&
                                    u.active &&
                                    u.id !== $page.props.auth.user.id
                                "
                                size="sm"
                                variant="ghost"
                                data-test="preview-person"
                                @click="
                                    router.post(
                                        PreviewController.person.url(u.id),
                                    )
                                "
                                >{{ $t('core:preview.start') }}</Button
                            >
                            <Button
                                v-if="mayData"
                                as-child
                                size="sm"
                                variant="ghost"
                                data-test="person-data"
                                ><Link
                                    :href="PersonDataController.show(u.id)"
                                    >{{ $t('core:privacy.button') }}</Link
                                ></Button
                            >
                            <template
                                v-if="
                                    !u.anonymous &&
                                    u.id !== $page.props.auth.user.id
                                "
                            >
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    class="text-destructive"
                                    data-test="delete"
                                    @click="askDelete(u)"
                                    >{{ $t('core:users.delete') }}</Button
                                >
                                <Button
                                    v-if="u.active"
                                    size="sm"
                                    variant="ghost"
                                    data-test="deactivate"
                                    @click="askDeactivate(u)"
                                    >{{ $t('core:users.deactivate') }}</Button
                                >
                                <Button
                                    v-else
                                    size="sm"
                                    variant="ghost"
                                    :disabled="deactivation.processing"
                                    @click="reactivate(u)"
                                    >{{ $t('core:users.reactivate') }}</Button
                                >
                            </template>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <PeopleListDialog v-model:open="listing" />

    <FormDialog
        v-model:open="open"
        :title="$t(person ? 'core:users.edit_roles' : 'core:users.invite')"
        :description="
            person ? person.name : $t('core:users.invite_description')
        "
        :save="$t(person ? 'core:users.save' : 'core:users.send')"
        :processing="form.processing"
        @submit="submit"
    >
        <template v-if="!person?.portal">
            <TextField
                v-model="form.name"
                name="name"
                :label="$t('core:users.name')"
                :errors="errors"
                required
            />
            <TextField
                v-model="form.email"
                name="email"
                type="email"
                :label="$t('core:users.email')"
                :errors="errors"
                required
            />
        </template>
        <fieldset class="space-y-2 sm:col-span-2">
            <legend class="mb-1 text-sm font-medium">
                {{ $t('core:users.roles') }}
            </legend>
            <label
                v-for="role in roles"
                :key="role.value"
                class="flex items-center gap-2 text-sm"
            >
                <input
                    v-model="form.roles"
                    type="checkbox"
                    :value="role.value"
                    :disabled="!role.allowed"
                />
                {{ role.text }}
                <Badge v-if="role.own" variant="outline">{{
                    $t('core:roles_page.own')
                }}</Badge>
            </label>
            <InputError :message="errors.roles" />
        </fieldset>
        <template v-if="!person">
            <InvitationChoice
                v-for="(offer, name) in offers"
                :key="name"
                :model-value="chosen[name] ?? []"
                :name="name"
                :offer="offer"
                :error="errors[name]"
                @update:model-value="chosen[name] = $event"
            />
        </template>
    </FormDialog>

    <FormDialog
        v-model:open="leaving"
        :title="$t('core:users.deactivate_title', { name: leaver?.name ?? '' })"
        :description="$t('core:users.deactivate_description')"
        :save="$t('core:users.deactivate')"
        :processing="deactivation.processing"
        @submit="deactivate"
    >
        <InputError
            :message="
                (deactivation.errors as Record<string, string | undefined>).user
            "
        />
    </FormDialog>

    <FormDialog
        v-model:open="setting"
        :title="
            $t('core:users.set_password_title', {
                name: settingFor?.name ?? '',
            })
        "
        :description="$t('core:users.set_password_description')"
        :save="$t('core:users.set_password')"
        :processing="passwordForm.processing"
        @submit="setPassword"
    >
        <TextField
            v-model="passwordForm.password"
            name="password"
            type="password"
            autocomplete="new-password"
            :label="$t('core:users.new_password')"
            :errors="passwordForm.errors"
            required
        />
        <TextField
            v-model="passwordForm.password_confirmation"
            name="password_confirmation"
            type="password"
            autocomplete="new-password"
            :label="$t('core:users.new_password_confirmation')"
            :errors="passwordForm.errors"
            required
        />
    </FormDialog>

    <FormDialog
        v-model:open="resettingTwoFactor"
        :title="
            $t('core:users.reset_two_factor_title', {
                name: resetFor?.name ?? '',
            })
        "
        :description="$t('core:users.reset_two_factor_description')"
        :save="$t('core:users.reset_two_factor')"
        :processing="twoFactorReset.processing"
        @submit="resetTwoFactor"
    />

    <FormDialog
        v-model:open="deleting"
        :title="$t('core:users.delete_title', { name: doomed?.name ?? '' })"
        :description="$t('core:users.delete_description')"
        :save="$t('core:users.delete')"
        :processing="deletion.processing"
        @submit="destroy"
    >
        <InputError
            :message="
                (deletion.errors as Record<string, string | undefined>).user
            "
        />
    </FormDialog>
</template>
