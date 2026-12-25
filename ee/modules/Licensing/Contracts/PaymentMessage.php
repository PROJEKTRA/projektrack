<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Licensing\Contracts;

/** What a merchant of record tells, in the words of this module. */
final readonly class PaymentMessage
{
    public const string BOUGHT = 'bought';

    public const string RENEWED = 'renewed';

    public const string REFUNDED = 'refunded';

    /** Changed at the provider in a way only a person can judge. */
    public const string CHANGED = 'changed';

    public const string STOPPED = 'stopped';

    public const string RESUMED = 'resumed';

    public function __construct(
        public string $id,
        public string $type,
        public string $checkoutId,
        public ?string $subscription,
        public int $netMinor = 0,
        public string $currency = '',
    ) {}
}
