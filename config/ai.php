<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/*
 * AI (ADR-0009). Providers, keys and limits belong to each company and are
 * set on the screen; here is only what the operator of the server decides.
 */
return [

    // Models in the own network, which companies could not reach otherwise:
    // origins separated by commas, such as http://10.0.0.5:11434. Empty: only
    // public addresses with https.
    'internal_origins' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('AI_INTERNAL_ORIGINS', ''))))),

];
