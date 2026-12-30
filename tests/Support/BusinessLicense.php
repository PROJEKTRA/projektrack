<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Tests\Support;

use App\Licensing\InstanceId;
use App\Licensing\InstanceLicense;
use App\Licensing\LicenseToken;
use Illuminate\Support\Facades\DB;

/** A license for the Business edition with a key made for the test. */
final class BusinessLicense
{
    /** @return string the file of the instance, to delete afterwards */
    public static function install(): string
    {
        $file = sys_get_temp_dir().'/instance-id-'.bin2hex(random_bytes(6));
        app()->bind(InstanceId::class, fn () => new InstanceId($file));
        $pair = sodium_crypto_sign_keypair();
        config(['license-keys.keys' => [['kid' => 'k', 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)), 'valid_from' => '2026-09-01T00:00:00Z', 'valid_until' => '2027-12-31T00:00:00Z', 'status' => 'active']]]);
        // The one made before does not know this key.
        app()->forgetScopedInstances();
        app(InstanceLicense::class)->install(LicenseToken::encode([
            'addons' => [], 'features' => [], 'binding' => ['domains' => ['localhost'], 'instance_id' => app(InstanceId::class)->get()], 'customer' => ['id' => 'lc_1', 'name' => 'Primjer d.o.o.'],
            'edition' => 'business', 'plan' => 'founding_customer_business', 'issued_at' => '2026-09-02T09:00:00Z', 'not_before' => '2026-09-02T00:00:00Z', 'expires_at' => '2027-09-01T00:00:00Z',
            'grace' => ['expiry_days' => 14], 'iss' => 'projektra-licensing', 'kid' => 'k', 'license_id' => 'lic_01JD8QA2H6W4C8E0G2J4L6N8Q0', 'seats' => ['full' => 12, 'light' => 5], 'serial' => 3, 'status' => 'active', 'v' => 1,
        ], sodium_crypto_sign_secretkey($pair)));
        app()->forgetInstance(InstanceLicense::class);

        return $file;
    }

    /** No license any more. */
    public static function gone(): void
    {
        DB::table('instance_licenses')->delete();
        app()->forgetInstance(InstanceLicense::class);
        app()->forgetScopedInstances();
    }
}
