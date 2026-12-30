<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A tenant's brand (S-0911). Read it through App\Branding\Brand, which fills
 * empty values from the instance brand.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string|null $product_name
 * @property string|null $logo_file_id
 * @property string|null $favicon_file_id
 * @property bool $logo_light the logo stands on a light area (S-1820)
 * @property string|null $primary_color
 * @property string|null $email_sender_name
 * @property string|null $help_address https address or e-mail (S-1884)
 * @property string|null $legal_notice_url
 * @property string|null $privacy_url
 * @property string|null $terms_url
 * @property bool $show_powered_by
 * @property string|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
// show_powered_by is not fillable: only Brand::save() writes it, which asks for the license first (ADR-0006, S-1884).
#[Fillable(['product_name', 'logo_file_id', 'favicon_file_id', 'logo_light', 'primary_color', 'email_sender_name', 'help_address', 'legal_notice_url', 'privacy_url', 'terms_url', 'updated_by'])]
class BrandProfile extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['show_powered_by' => 'boolean', 'logo_light' => 'boolean'];
    }
}
