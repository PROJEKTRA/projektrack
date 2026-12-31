<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, useTemplateRef } from 'vue';
import BrandController from '@/actions/App/Http/Controllers/Admin/BrandController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { t } from '@/i18n/strings';
import { needsLightGround, pixels } from '@/lib/logoGround';

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('core:brand.title'),
                href: BrandController.edit(),
            },
        ],
    }),
});

const props = defineProps<{
    profile: {
        product_name: string | null;
        primary_color: string | null;
        email_sender_name: string | null;
        logo_light: boolean;
        help_address: string | null;
        legal_notice_url: string | null;
        privacy_url: string | null;
        terms_url: string | null;
    };
    /** Null without a license that allows to switch the line of the maker off. */
    showPoweredBy: boolean | null;
    instanceName: string;
    logoUrl: string | null;
    faviconUrl: string | null;
}>();

const form = useForm<{
    product_name: string;
    primary_color: string;
    email_sender_name: string;
    logo: File | null;
    remove_logo: boolean;
    logo_light: boolean;
    favicon: File | null;
    remove_favicon: boolean;
    help_address: string;
    legal_notice_url: string;
    privacy_url: string;
    terms_url: string;
    show_powered_by?: boolean;
}>({
    product_name: props.profile.product_name ?? '',
    primary_color: props.profile.primary_color ?? '',
    email_sender_name: props.profile.email_sender_name ?? '',
    logo: null,
    remove_logo: false,
    logo_light: props.profile.logo_light,
    favicon: null,
    remove_favicon: false,
    help_address: props.profile.help_address ?? '',
    legal_notice_url: props.profile.legal_notice_url ?? '',
    privacy_url: props.profile.privacy_url ?? '',
    terms_url: props.profile.terms_url ?? '',
    ...(props.showPoweredBy === null
        ? {}
        : { show_powered_by: props.showPoweredBy }),
});

const addresses = [
    { field: 'legal_notice_url', label: 'core:links.legal_notice' },
    { field: 'privacy_url', label: 'core:links.privacy' },
    { field: 'terms_url', label: 'core:links.terms' },
] as const;

// The colour of the standard theme (--pt-blue, resources/css/tokens.css): what an empty field means.
const STANDARD_COLOR = '#005eff';
const standardColor = computed(() => {
    const token = getComputedStyle(document.documentElement)
        .getPropertyValue('--pt-blue')
        .trim();

    return /^#[0-9a-f]{6}$/i.test(token) ? token.toLowerCase() : STANDARD_COLOR;
});
const shownColor = computed(() => form.primary_color || standardColor.value);

const logoInput = useTemplateRef('logoInput');
const faviconInput = useTemplateRef('faviconInput');

function pickLogo(event: Event): void {
    const input = event.target as HTMLInputElement;
    form.logo = input.files?.[0] ?? null;
    dropPicked();
    picked.value = form.logo ? URL.createObjectURL(form.logo) : null;
    void ground(form.logo);
}

// A dark logo without a ground of its own gets the light one; the switch below takes it away again (S-2125).
async function ground(logo: File | null): Promise<void> {
    const colours = logo ? await pixels(logo) : null;
    if (colours && form.logo === logo) {
        form.logo_light = needsLightGround(colours);
    }
}

// The logo as it will stand on the sidebar, also a new one that is not saved yet (S-1820).
const picked = ref<string | null>(null);
const shownLogo = computed(
    () => picked.value ?? (form.remove_logo ? null : props.logoUrl),
);

function dropPicked(): void {
    if (picked.value) {
        URL.revokeObjectURL(picked.value);
        picked.value = null;
    }
}
onBeforeUnmount(dropPicked);

function pickFavicon(event: Event): void {
    const input = event.target as HTMLInputElement;
    form.favicon = input.files?.[0] ?? null;
}

function save(): void {
    form.post(BrandController.update.url(), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => {
            form.reset('logo', 'remove_logo', 'favicon', 'remove_favicon');
            dropPicked();
            if (logoInput.value) {
                logoInput.value.value = '';
            }
            if (faviconInput.value) {
                faviconInput.value.value = '';
            }
        },
    });
}
</script>

<template>
    <Head :title="$t('core:brand.title')" />

    <form class="max-w-2xl space-y-6 px-4 py-6" @submit.prevent="save">
        <Heading
            :title="$t('core:brand.title')"
            :description="$t('core:brand.description')"
        />

        <div class="grid gap-2">
            <Label for="product_name">{{
                $t('core:brand.product_name')
            }}</Label>
            <Input
                id="product_name"
                v-model="form.product_name"
                maxlength="60"
                :placeholder="instanceName"
                aria-describedby="product_name-help"
            />
            <p id="product_name-help" class="text-sm text-muted-foreground">
                {{ $t('core:brand.product_name_help', { name: instanceName }) }}
            </p>
            <InputError :message="form.errors.product_name" />
        </div>

        <div class="grid gap-2">
            <Label for="logo">{{ $t('core:brand.logo') }}</Label>
            <img
                v-if="logoUrl && !form.remove_logo"
                :src="logoUrl"
                alt=""
                class="h-16 w-auto max-w-64 justify-self-start rounded-md border object-contain"
                :class="{ 'bg-logo-ground p-1': form.logo_light }"
                data-test="brand-logo"
            />
            <!-- The browser's own file field speaks its own language: a labelled button does the choosing. -->
            <div class="flex flex-wrap items-center gap-3">
                <input
                    id="logo"
                    ref="logoInput"
                    type="file"
                    accept="image/png,image/jpeg,image/webp"
                    class="peer sr-only"
                    aria-describedby="logo-help"
                    data-test="brand-logo-input"
                    @change="pickLogo"
                />
                <Button
                    as-child
                    variant="secondary"
                    class="cursor-pointer peer-focus-visible:ring-2 peer-focus-visible:ring-ring peer-focus-visible:ring-offset-2"
                    ><label for="logo">{{
                        $t('core:brand.logo_choose')
                    }}</label></Button
                >
                <span
                    class="text-sm text-muted-foreground"
                    data-test="brand-logo-name"
                    ><bdi v-if="form.logo">{{ form.logo.name }}</bdi
                    ><template v-else>{{
                        $t('core:brand.logo_none')
                    }}</template></span
                >
            </div>
            <p id="logo-help" class="text-sm text-muted-foreground">
                {{ $t('core:brand.logo_help') }}
            </p>
            <label v-if="logoUrl" class="flex items-center gap-2 text-sm">
                <input
                    v-model="form.remove_logo"
                    type="checkbox"
                    class="size-4 rounded border-input"
                />
                {{ $t('core:brand.remove_logo') }}
            </label>
            <template v-if="shownLogo">
                <label class="flex items-center gap-2 text-sm">
                    <input
                        v-model="form.logo_light"
                        type="checkbox"
                        class="size-4 rounded border-input"
                        data-test="logo-light"
                    />
                    {{ $t('core:brand.logo_light') }}
                </label>
                <div
                    class="flex w-64 max-w-full flex-wrap items-center gap-x-2 gap-y-1 rounded-md bg-sidebar p-3 text-sm font-semibold text-sidebar-foreground"
                    data-test="logo-preview"
                >
                    <img
                        :src="shownLogo"
                        :alt="$t('core:brand.logo_preview')"
                        class="h-10 w-auto max-w-44 min-w-8 shrink-0 rounded-md object-contain"
                        :class="{ 'bg-logo-ground p-0.5': form.logo_light }"
                    />
                    <span class="min-w-0 flex-auto truncate">{{
                        form.product_name || instanceName
                    }}</span>
                </div>
            </template>
            <InputError :message="form.errors.logo" />
        </div>

        <div class="grid gap-2">
            <Label for="favicon">{{ $t('core:brand.favicon') }}</Label>
            <img
                v-if="faviconUrl && !form.remove_favicon"
                :src="faviconUrl"
                alt=""
                class="size-8 rounded-md border object-contain"
                data-test="brand-favicon"
            />
            <div class="flex flex-wrap items-center gap-3">
                <input
                    id="favicon"
                    ref="faviconInput"
                    type="file"
                    accept="image/png,image/jpeg,image/webp"
                    class="peer sr-only"
                    aria-describedby="favicon-help"
                    data-test="brand-favicon-input"
                    @change="pickFavicon"
                />
                <Button
                    as-child
                    variant="secondary"
                    class="cursor-pointer peer-focus-visible:ring-2 peer-focus-visible:ring-ring peer-focus-visible:ring-offset-2"
                    ><label for="favicon">{{
                        $t('core:brand.logo_choose')
                    }}</label></Button
                >
                <span class="text-sm text-muted-foreground"
                    ><bdi v-if="form.favicon">{{ form.favicon.name }}</bdi
                    ><template v-else>{{
                        $t('core:brand.logo_none')
                    }}</template></span
                >
            </div>
            <p id="favicon-help" class="text-sm text-muted-foreground">
                {{ $t('core:brand.favicon_help') }}
            </p>
            <label v-if="faviconUrl" class="flex items-center gap-2 text-sm">
                <input
                    v-model="form.remove_favicon"
                    type="checkbox"
                    class="size-4 rounded border-input"
                />
                {{ $t('core:brand.remove_favicon') }}
            </label>
            <InputError :message="form.errors.favicon" />
        </div>

        <div class="grid gap-2">
            <Label for="primary_color">{{
                $t('core:brand.primary_color')
            }}</Label>
            <div class="flex flex-wrap items-center gap-3">
                <input
                    id="primary_color"
                    :value="shownColor"
                    type="color"
                    class="h-10 w-14 rounded-md border border-input"
                    aria-describedby="primary_color-help"
                    @input="
                        form.primary_color = (
                            $event.target as HTMLInputElement
                        ).value
                    "
                />
                <bdi
                    dir="ltr"
                    class="font-mono text-sm tabular-nums"
                    data-test="brand-color-value"
                    >{{ shownColor }}</bdi
                >
                <span
                    v-if="!form.primary_color"
                    class="text-sm text-muted-foreground"
                    >{{ $t('core:brand.color_default') }}</span
                >
                <Button
                    v-if="form.primary_color"
                    type="button"
                    variant="ghost"
                    @click="form.primary_color = ''"
                    >{{ $t('core:brand.reset_color') }}</Button
                >
            </div>
            <p id="primary_color-help" class="text-sm text-muted-foreground">
                {{ $t('core:brand.primary_color_help') }}
            </p>
            <InputError :message="form.errors.primary_color" />
        </div>

        <div class="grid gap-2">
            <Label for="email_sender_name">{{
                $t('core:brand.email_sender_name')
            }}</Label>
            <Input
                id="email_sender_name"
                v-model="form.email_sender_name"
                maxlength="80"
                aria-describedby="email_sender_name-help"
            />
            <p
                id="email_sender_name-help"
                class="text-sm text-muted-foreground"
            >
                {{ $t('core:brand.email_sender_name_help') }}
            </p>
            <InputError :message="form.errors.email_sender_name" />
        </div>

        <fieldset class="space-y-4" data-test="own-addresses">
            <legend class="text-base font-medium">
                {{ $t('core:brand.links') }}
            </legend>
            <p id="links-help" class="text-sm text-muted-foreground">
                {{ $t('core:brand.links_help') }}
            </p>
            <div
                v-for="address in addresses"
                :key="address.field"
                class="grid gap-2"
            >
                <Label :for="address.field">{{ $t(address.label) }}</Label>
                <Input
                    :id="address.field"
                    v-model="form[address.field]"
                    type="url"
                    dir="ltr"
                    maxlength="500"
                    aria-describedby="links-help"
                />
                <InputError :message="form.errors[address.field]" />
            </div>
            <div class="grid gap-2">
                <Label for="help_address">{{
                    $t('core:brand.help_address')
                }}</Label>
                <Input
                    id="help_address"
                    v-model="form.help_address"
                    dir="ltr"
                    maxlength="500"
                    aria-describedby="help_address-help"
                />
                <p id="help_address-help" class="text-sm text-muted-foreground">
                    {{ $t('core:brand.help_address_help') }}
                </p>
                <InputError :message="form.errors.help_address" />
            </div>
        </fieldset>

        <div v-if="showPoweredBy !== null" class="grid gap-2">
            <label class="flex items-center gap-2 text-sm">
                <input
                    v-model="form.show_powered_by"
                    type="checkbox"
                    class="size-4 rounded border-input"
                    aria-describedby="powered_by-help"
                    data-test="show-powered-by"
                />
                {{ $t('core:brand.powered_by') }}
            </label>
            <p id="powered_by-help" class="text-sm text-muted-foreground">
                {{ $t('core:brand.powered_by_help') }}
            </p>
            <InputError :message="form.errors.show_powered_by" />
        </div>

        <Button
            type="submit"
            :disabled="form.processing"
            data-test="save-brand-button"
            >{{ $t('core:common.save') }}</Button
        >
    </form>
</template>
