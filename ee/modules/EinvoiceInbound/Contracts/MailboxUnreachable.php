<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Contracts;

use RuntimeException;

/** The mail server did not answer as expected. The message is the key of a string, never what the server said. */
final class MailboxUnreachable extends RuntimeException {}
