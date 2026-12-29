<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/*
 * For tests/amp/update.sh: asks for the update as the button on the page does
 * (its rights and its password are tested in tests/Feature/Update). Runs in
 * the folder of the installation.
 */

use App\Doctor\DoctorAccess;
use App\Models\User;
use App\Tenancy\TenantContext;
use App\Update\Updates;
use Illuminate\Contracts\Console\Kernel;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$operator = $app->make(DoctorAccess::class)->operatorTenant() ?? exit('There is no operator.');
$app->make(TenantContext::class)->run($operator, fn () => $app->make(Updates::class)->request(User::query()->where('email', 'admin@example.test')->firstOrFail(), '0.31.1'));
