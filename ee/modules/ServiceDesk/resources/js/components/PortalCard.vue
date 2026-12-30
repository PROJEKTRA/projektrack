<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import PortalAccessController from '@/actions/Modules/ServiceDesk/Http/PortalAccessController';
import FormDialog from '@/components/FormDialog.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import PlaceFields from './PlaceFields.vue';
import type { PlaceProject } from './PlaceFields.vue';

/** On the page of a customer: who of its contacts is in the portal, and where its requests go. */
export type PortalContact = {
    contact_id: string | null;
    name: string;
    email: string | null;
    state: 'none' | 'invited' | 'active' | 'closed';
    account: {
        id: string;
        email: string;
        sees_all: boolean;
        invited_at: string;
        closed_at: string | null;
    } | null;
    other_address: boolean;
    open_requests: number;
    /** Those of them that nobody else at the customer may read. */
    private_requests: number;
};

const props = defineProps<{
    panel: {
        company: string;
        contacts: PortalContact[];
        places: {
            request_type_id: string | null;
            project_id: string;
            work_package_id: string | null;
            project: string;
            package: string | null;
        }[];
        projects: PlaceProject[];
        kinds: { id: string; name: string }[];
        may: { invite: boolean; close: boolean; place: boolean };
    };
}>();

const stay = { preserveScroll: true };
const error = ref<string | undefined>();

function invite(contact: PortalContact): void {
    error.value = undefined;
    router.post(
        PortalAccessController.invite.url({
            company: props.panel.company,
            contact: contact.contact_id ?? '',
        }),
        { sees_all: contact.account?.sees_all ?? false },
        {
            ...stay,
            onError: (errors) => (error.value = Object.values(errors)[0]),
        },
    );
}

function seeAll(contact: PortalContact, all: boolean): void {
    if (contact.account) {
        router.patch(
            PortalAccessController.change.url({
                company: props.panel.company,
                account: contact.account.id,
            }),
            { sees_all: all },
            stay,
        );
    }
}

const closing = ref<PortalContact | null>(null);
const closeForm = useForm({ contact_id: '' });

function close(): void {
    const account = closing.value?.account;

    if (account) {
        closeForm
            .transform((data) => ({ contact_id: data.contact_id || null }))
            .delete(
                PortalAccessController.close.url({
                    company: props.panel.company,
                    account: account.id,
                }),
                { ...stay, onSuccess: () => (closing.value = null) },
            );
    }
}

const placing = ref(false);
const placeForm = useForm({
    request_type_id: '',
    project_id: '',
    work_package_id: '',
});
const kindName = (id: string | null) =>
    props.panel.kinds.find((k) => k.id === id)?.name ??
    t('servicedesk:place_all');

function savePlace(): void {
    placeForm
        .transform((data) => ({
            request_type_id: data.request_type_id || null,
            project_id: data.project_id || null,
            work_package_id: data.work_package_id || null,
        }))
        .put(PortalAccessController.place.url(props.panel.company), {
            ...stay,
            onSuccess: () => (placing.value = false),
        });
}

const others = computed(() =>
    props.panel.contacts.filter(
        (c) => c.contact_id && c.contact_id !== closing.value?.contact_id,
    ),
);
</script>

<template>
    <section class="space-y-4 rounded-lg border p-4" data-test="portal-card">
        <h2 class="font-medium">{{ $t('servicedesk:card.title') }}</h2>
        <InputError :message="error" />
        <p v-if="panel.contacts.length === 0" class="text-sm">
            {{ $t('servicedesk:card.no_contacts') }}
        </p>
        <ul class="space-y-3 text-sm">
            <li
                v-for="c in panel.contacts"
                :key="c.contact_id ?? c.account?.id"
                class="space-y-1"
                data-test="portal-contact"
            >
                <div class="flex flex-wrap items-center gap-2">
                    <bdi class="font-medium">{{ c.name }}</bdi>
                    <Badge
                        :variant="
                            c.state === 'active' ? 'default' : 'secondary'
                        "
                        >{{ $t(`servicedesk:card.state.${c.state}`) }}</Badge
                    >
                    <span
                        v-if="c.state === 'invited' && c.account"
                        class="text-muted-foreground"
                        ><bdi>{{ formatDay(c.account.invited_at) }}</bdi></span
                    >
                    <Badge
                        v-if="c.account?.sees_all && c.state !== 'closed'"
                        variant="outline"
                        >{{ $t('servicedesk:card.sees_all') }}</Badge
                    >
                </div>
                <p v-if="c.contact_id === null">
                    {{ $t('servicedesk:card.contact_gone') }}
                </p>
                <p v-if="c.other_address" role="note">
                    {{
                        $t('servicedesk:card.other_address', {
                            old: c.account?.email ?? '',
                            new: c.email ?? '',
                        })
                    }}
                    <template v-if="c.private_requests > 0">{{
                        $t('servicedesk:card.private_lost', {
                            count: c.private_requests,
                        })
                    }}</template>
                </p>
                <div v-if="panel.may.close" class="flex flex-wrap gap-2">
                    <Button
                        v-if="
                            panel.may.invite &&
                            c.contact_id &&
                            c.email &&
                            (c.state !== 'active' || c.other_address)
                        "
                        size="sm"
                        variant="outline"
                        :aria-label="`${$t(`servicedesk:card.invite.${c.other_address ? 'new_address' : c.state}`)}: ${c.name}`"
                        data-test="invite"
                        @click="invite(c)"
                        >{{
                            $t(
                                `servicedesk:card.invite.${c.other_address ? 'new_address' : c.state}`,
                            )
                        }}</Button
                    >
                    <template v-if="c.account && c.state !== 'closed'">
                        <label
                            v-if="panel.may.invite || c.account.sees_all"
                            class="flex items-center gap-2"
                            ><input
                                type="checkbox"
                                :checked="c.account.sees_all"
                                @change="seeAll(c, !c.account.sees_all)"
                            />{{ $t('servicedesk:card.sees_all') }}</label
                        >
                        <Button
                            size="sm"
                            variant="ghost"
                            :aria-label="`${$t('servicedesk:card.close')}: ${c.name}`"
                            data-test="close-account"
                            @click="
                                closeForm.reset();
                                closing = c;
                            "
                            >{{ $t('servicedesk:card.close') }}</Button
                        >
                    </template>
                    <span
                        v-if="!c.email && c.contact_id"
                        class="text-muted-foreground"
                        >{{ $t('servicedesk:card.no_address') }}</span
                    >
                </div>
            </li>
        </ul>

        <div v-if="panel.may.place" class="space-y-2 text-sm">
            <h3 class="font-medium">{{ $t('servicedesk:card.places') }}</h3>
            <p v-if="panel.places.length === 0">
                {{ $t('servicedesk:card.no_place') }}
            </p>
            <ul class="space-y-1">
                <li
                    v-for="p in panel.places"
                    :key="p.request_type_id ?? ''"
                    data-test="place-row"
                >
                    <bdi>{{ kindName(p.request_type_id) }}</bdi>:
                    <bdi>{{ p.project }}</bdi>
                    <template v-if="p.package">
                        · <bdi>{{ p.package }}</bdi></template
                    >
                </li>
            </ul>
            <Button size="sm" variant="outline" @click="placing = true">{{
                $t('servicedesk:card.place_set')
            }}</Button>
        </div>
    </section>

    <FormDialog
        :open="closing !== null"
        :title="$t('servicedesk:card.close')"
        :description="
            $t('servicedesk:card.close_hint', {
                name: closing?.name ?? '',
                count: closing?.open_requests ?? 0,
            })
        "
        :save="$t('servicedesk:card.close')"
        :processing="closeForm.processing"
        @update:open="(open) => !open && (closing = null)"
        @submit="close"
    >
        <p
            v-if="(closing?.private_requests ?? 0) > 0"
            class="text-sm sm:col-span-2"
            role="note"
            data-test="private-stay"
        >
            {{
                $t('servicedesk:card.close_private', {
                    count: closing?.private_requests ?? 0,
                })
            }}
        </p>
        <SelectField
            v-if="
                panel.may.invite &&
                (closing?.open_requests ?? 0) > (closing?.private_requests ?? 0)
            "
            v-model="closeForm.contact_id"
            class="sm:col-span-2"
            name="contact_id"
            :label="$t('servicedesk:card.new_contact')"
            :errors="closeForm.errors"
            :options="[
                { value: '', text: t('servicedesk:card.nobody') },
                ...others.map((c) => ({
                    value: c.contact_id ?? '',
                    text: c.name,
                })),
            ]"
        />
    </FormDialog>

    <FormDialog
        v-model:open="placing"
        :title="$t('servicedesk:card.places')"
        :description="$t('servicedesk:card.place_hint')"
        :save="$t('servicedesk:save')"
        :processing="placeForm.processing"
        @submit="savePlace"
    >
        <SelectField
            v-if="panel.kinds.length > 0"
            v-model="placeForm.request_type_id"
            class="sm:col-span-2"
            name="request_type_id"
            :label="$t('servicedesk:field.kind')"
            :errors="placeForm.errors"
            :options="[
                { value: '', text: t('servicedesk:place_all') },
                ...panel.kinds.map((k) => ({ value: k.id, text: k.name })),
            ]"
        />
        <PlaceFields
            v-model:project="placeForm.project_id"
            v-model:package="placeForm.work_package_id"
            :projects="panel.projects"
            :errors="placeForm.errors"
            :none="$t('servicedesk:card.no_project')"
        />
    </FormDialog>
</template>
