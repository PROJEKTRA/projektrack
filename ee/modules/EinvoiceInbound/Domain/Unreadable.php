<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Domain;

use RuntimeException;

/** Not an e-invoice, or one without what every invoice has. The message is the key of a string. */
final class Unreadable extends RuntimeException {}
