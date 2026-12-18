<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Modules\Crm\Contracts\ProspectHold;
use Modules\EinvoiceInbound\Domain\ProspectPurchases;
use Modules\Licensing\Domain\ProspectOrders;

it('keeps a prospect that a licence order or a supplier invoice needs (GS-02)', function () {
    $classes = array_map(get_class(...), iterator_to_array(app()->tagged(ProspectHold::TAG), false));

    expect($classes)->toContain(ProspectOrders::class, ProspectPurchases::class);
});
