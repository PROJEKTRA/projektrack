<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

return [

    /*
     * S-1743: wiping the data of a company. Off unless the operator names, by its slug, the one company
     * of this instance it is for. Without it the page does not exist.
     */
    'data_reset' => [
        'company' => env('DATA_RESET_COMPANY', ''),
    ],

];
