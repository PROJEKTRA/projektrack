<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Branding;

use App\Audit\AuditLog;
use App\Authorization\UserType;
use App\Licensing\EditionGate;
use App\Models\BrandProfile;
use App\Models\StoredFile;
use App\Models\User;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * The brand a user sees (S-0911, ADR-0006 section 8): the tenant's brand
 * profile, then the instance brand (config/brand.php). Strings use it for
 * {brand}; the page title, logo, theme color and e-mail sender read it here.
 * Cached per tenant, because jobs may switch tenants.
 */
final class Brand
{
    /** The surfaces a button must stand out from, the hardest of each mode (resources/css/tokens.css). */
    public const string LIGHT_SURFACE = '#f5f7f7';

    public const string DARK_SURFACE = '#0b1530';

    /** @var array<string, array{name: string, primaryColor: string|null, logoFileId: string|null, faviconFileId: string|null, logoLight: bool, senderName: string, poweredBy: bool, links: array{help: string|null, legalNotice: string|null, privacy: string|null, terms: string|null}}> */
    private array $resolved = [];

    private bool $customers = false;

    public function __construct(
        private readonly TenantContext $tenants,
        private readonly AuditLog $audit,
    ) {}

    /** @return array{name: string, primaryColor: string|null, logoFileId: string|null, faviconFileId: string|null, logoLight: bool, senderName: string, poweredBy: bool, links: array{help: string|null, legalNotice: string|null, privacy: string|null, terms: string|null}} */
    public function current(): array
    {
        $key = $this->tenants->has() ? $this->tenants->id() : '';

        return $this->resolved[$key] ??= $this->resolve();
    }

    /** The sender of the instance, whatever a tenant calls itself. */
    public static function instanceName(): string
    {
        $sender = config('brand.email_sender_name');

        return is_string($sender) && $sender !== '' ? $sender : config()->string('brand.name');
    }

    public function name(): string
    {
        return $this->outside() ? $this->forCustomers()['name'] : $this->current()['name'];
    }

    /**
     * What a customer sees in the portal and in mails from it (S-1970, S-1975): the company, never the shipped
     * name of the program nor the mark of its maker.
     *
     * @return array{name: string, logoUrl: string|null, logoLight: bool, licensorMark: bool, poweredBy: bool}
     */
    public function forCustomers(): array
    {
        $name = $this->profile()->product_name ?? null;

        return [
            'name' => $name !== null && $name !== '' ? $name : $this->tenants->current()->name,
            'logoUrl' => $this->logoUrl(), 'logoLight' => $this->current()['logoLight'], 'licensorMark' => false, 'poweredBy' => $this->current()['poweredBy'],
        ];
    }

    /**
     * Builds and sends a mail to a customer with the brand of the company.
     *
     * @template T
     *
     * @param  Closure(): T  $do
     * @return T
     */
    public function toCustomers(Closure $do): mixed
    {
        [$before, $this->customers] = [$this->customers, true];
        try {
            return $do();
        } finally {
            $this->customers = $before;
        }
    }

    /** The name every mail comes from. */
    public function senderName(): string
    {
        $own = $this->profile()->email_sender_name ?? null;

        return ! $this->outside() || ($own !== null && $own !== '') ? $this->current()['senderName'] : $this->forCustomers()['name'];
    }

    private function outside(): bool
    {
        $user = auth()->user();

        return $this->customers || $user instanceof User && $user->user_type === UserType::Portal && $this->tenants->has();
    }

    /**
     * The name a visitor may see before sign-in: the tenant's own product name,
     * else nothing. The shipped product name is never shown to anonymous
     * visitors (invisible by default: no fingerprint before sign-in).
     */
    public function publicName(): string
    {
        $title = config('brand.login_title');

        return $this->profile()->product_name ?? (is_string($title) ? $title : '');
    }

    /** The name for the current request: full when signed in, public otherwise. */
    public function nameForRequest(): string
    {
        return auth()->check() ? $this->name() : $this->publicName();
    }

    /** Relative URL of the logo, or null for the shipped mark. */
    public function logoUrl(): ?string
    {
        $file = $this->current()['logoFileId'];

        return $file !== null ? route('brand.logo', ['version' => $file], false) : null;
    }

    /** Relative URL of the icon of the tab, or null without one: the page then shows the logo. */
    public function faviconUrl(): ?string
    {
        $file = $this->current()['faviconFileId'];

        return $file !== null ? route('brand.favicon', ['version' => $file], false) : null;
    }

    /**
     * The logo itself, for documents that embed it (service report PDF and
     * Word file, S-0954); they never fetch it from a URL. Null without a logo.
     *
     * @return array{mime: string, bytes: string}|null
     */
    public function logoImage(): ?array
    {
        $id = $this->current()['logoFileId'];
        $file = $id === null ? null : StoredFile::query()->find($id);
        // A logo the virus scan found infected is never put into a document.
        $bytes = $file === null || ! $file->isImage() || $file->isInfected() ? null : Storage::disk($file->disk)->get($file->storage_key);

        return $file === null || $bytes === null || $bytes === '' ? null : ['mime' => $file->mime_type, 'bytes' => $bytes];
    }

    /**
     * Whether the licensor's mark stands for the brand: only after sign-in, and
     * only while neither the tenant nor the instance has a brand of its own.
     */
    private function licensorMark(): bool
    {
        return auth()->check() && $this->current()['logoFileId'] === null && $this->name() === config('brand.shipped_name');
    }

    /**
     * Shared Inertia prop `brand`.
     *
     * @return array{name: string, logoUrl: string|null, logoLight: bool, licensorMark: bool, poweredBy: bool, links: array{help: string|null, legalNotice: string|null, privacy: string|null, terms: string|null}}
     */
    public function toArray(): array
    {
        $brand = $this->current();

        return [
            'name' => $this->nameForRequest(), 'logoUrl' => $this->logoUrl(), 'logoLight' => $brand['logoLight'], 'licensorMark' => $this->licensorMark(), 'poweredBy' => $brand['poweredBy'],
            // Notice, privacy and terms for everybody (S-1884); help belongs to the help of the program.
            'links' => ['help' => auth()->check() ? $brand['links']['help'] : null] + $brand['links'],
        ];
    }

    /**
     * CSS for the page head: the primary color and a readable text color on
     * it, per mode. A color that disappears on the light or the dark surface
     * is darkened or lightened there until it has 3:1 (brand.md 4.6), as text of
     * a link until it has 4.5:1; the stored color stays. Only validated #rrggbb values reach the stylesheet.
     */
    public function themeCss(): ?string
    {
        $color = $this->current()['primaryColor'];

        if ($color === null) {
            return null;
        }

        $onSidebar = self::readableOn($color);
        $light = self::visibleOn($color, self::LIGHT_SURFACE, '#000000');
        $dark = self::visibleOn($color, self::DARK_SURFACE, '#ffffff');

        return ':root{--primary:'.$light.';--primary-foreground:'.self::readableOn($light).';--link:'.self::visibleOn($color, self::LIGHT_SURFACE, '#000000', 4.5).";--sidebar-primary:{$color};--sidebar-primary-foreground:{$onSidebar};}"
            .'html.dark{--primary:'.$dark.';--primary-foreground:'.self::readableOn($dark).';--link:'.self::visibleOn($color, self::DARK_SURFACE, '#ffffff', 4.5).';}';
    }

    /** The color itself, or mixed with black or white in small steps until it stands out enough on the surface (WCAG 1.4.11: 3:1, text 1.4.3: 4.5:1). */
    private static function visibleOn(string $color, string $surface, string $towards, float $ratio = 3.0): string
    {
        $from = self::channels($color);
        $to = self::channels($towards);
        for ($step = 0; $step < 20; $step++) {
            $mixed = '#'.implode('', array_map(fn (int $a, int $b): string => sprintf('%02x', (int) round($a + ($b - $a) * $step / 20)), $from, $to));
            if (self::contrast($mixed, $surface) >= $ratio) {
                return $mixed;
            }
        }

        return $towards;
    }

    /** WCAG contrast of two #rrggbb colors, 1 to 21. */
    public static function contrast(string $a, string $b): float
    {
        $one = self::luminance($a) + 0.05;
        $two = self::luminance($b) + 0.05;

        return max($one, $two) / min($one, $two);
    }

    /** @return list<int> red, green, blue */
    private static function channels(string $color): array
    {
        return array_map(fn (string $hex): int => (int) hexdec($hex), str_split(substr($color, 1), 2));
    }

    private static function luminance(string $color): float
    {
        [$r, $g, $b] = array_map(function (int $value): float {
            $c = $value / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, self::channels($color));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    public function profile(): ?BrandProfile
    {
        return $this->tenants->has() ? BrandProfile::query()->first() : null;
    }

    /**
     * Store the tenant's brand; empty values fall back to the instance brand.
     *
     * @param  array{product_name?: string|null, primary_color?: string|null, email_sender_name?: string|null, logo_file_id?: string|null, favicon_file_id?: string|null, logo_light?: bool, help_address?: string|null, legal_notice_url?: string|null, privacy_url?: string|null, terms_url?: string|null, show_powered_by?: bool}  $values
     */
    public function save(array $values, User $actor): BrandProfile
    {
        $profile = BrandProfile::query()->firstOrNew();
        if (isset($values['show_powered_by']) && $values['show_powered_by'] !== ($profile->show_powered_by ?? true)) {
            if (! $values['show_powered_by'] && ! app(EditionGate::class)->whiteLabel()) {
                throw ValidationException::withMessages(['show_powered_by' => __('core:brand.powered_by_license')]);
            }
            $profile->show_powered_by = $values['show_powered_by'];
        }
        unset($values['show_powered_by']);
        $profile->fill([
            ...array_map(fn (mixed $value): mixed => $value === '' ? null : $value, $values),
            'updated_by' => $actor->id,
        ]);
        // A new profile counts only the values it sets, not the empty ones.
        $changed = array_keys(array_filter($profile->getDirty(), fn (mixed $value, string $field): bool => $profile->exists || $field === 'show_powered_by' || ! in_array($value, [null, false], true), ARRAY_FILTER_USE_BOTH));
        $changed = array_values(array_diff($changed, ['updated_by', 'tenant_id', 'id']));

        if ($changed === []) {
            return $profile;
        }
        $profile->save();

        $this->audit->record('branding.changed', $profile, ['fields' => $changed], $actor);
        unset($this->resolved[$this->tenants->id()]);

        return $profile;
    }

    public static function isColor(mixed $value): bool
    {
        return is_string($value) && preg_match('/^#[0-9a-f]{6}\z/', $value) === 1;
    }

    /** Black or white, whichever reads better on the color (WCAG relative luminance). */
    public static function readableOn(string $color): string
    {
        return self::contrast($color, '#ffffff') >= self::contrast($color, '#000000') ? '#ffffff' : '#000000';
    }

    /** @return array{name: string, primaryColor: string|null, logoFileId: string|null, faviconFileId: string|null, logoLight: bool, senderName: string, poweredBy: bool, links: array{help: string|null, legalNotice: string|null, privacy: string|null, terms: string|null}} */
    private function resolve(): array
    {
        $profile = $this->profile();
        $name = $profile?->product_name ?: config()->string('brand.name');
        $color = $profile?->primary_color ?: config('brand.primary_color');
        $color = is_string($color) ? strtolower($color) : null;
        $sender = $profile?->email_sender_name ?: config('brand.email_sender_name');

        return [
            'name' => $name,
            'primaryColor' => is_string($color) && self::isColor($color) ? $color : null,
            'logoFileId' => $profile?->logo_file_id,
            'faviconFileId' => $profile?->favicon_file_id,
            'logoLight' => $profile !== null && $profile->logo_light,
            'senderName' => is_string($sender) && $sender !== '' ? $sender : $name,
            // Without the right license, and when it has ended, the line is back (ADR-0006, S-1884).
            'poweredBy' => $profile === null || $profile->show_powered_by || ! app(EditionGate::class)->whiteLabel(),
            'links' => ['help' => $profile?->help_address, 'legalNotice' => $profile?->legal_notice_url, 'privacy' => $profile?->privacy_url, 'terms' => $profile?->terms_url],
        ];
    }
}
