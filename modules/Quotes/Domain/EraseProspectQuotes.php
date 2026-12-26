<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Models\AppNotification;
use App\SharedLinks\SharedLinks;
use Modules\Crm\Contracts\ProspectErased;

/**
 * The quotes of an erased prospect keep what was sent. Links, recipient
 * addresses, titles, drafts, notices and the answer of the person go (GS-02).
 */
final class EraseProspectQuotes
{
    public function __construct(private readonly SharedLinks $links, private readonly QuoteFiles $files) {}

    public function handle(ProspectErased $event): void
    {
        foreach (Quote::query()->where('company_id', $event->companyId)->get() as $quote) {
            $versions = QuoteVersion::query()->where('quote_id', $quote->id);
            foreach ((clone $versions)->get(['id', 'status']) as $version) {
                // The files of a sent quote are part of its sealed content.
                if ($version->isDraft()) {
                    $this->files->clear($version, $event->actor);
                }
                $this->links->revokeAllFor(QuoteLink::TYPE, $version->id, $event->actor);
                $this->links->forgetRecipients(QuoteLink::TYPE, $version->id);
                QuoteDelivery::query()->where('quote_version_id', $version->id)->delete();
            }
            QuoteLine::query()->whereIn('quote_version_id', (clone $versions)->where('status', 'draft')->select('id'))->delete();
            (clone $versions)->where('status', 'draft')->update(['intro' => null, 'closing' => null, 'net_minor' => 0]);
            // The notice about the answer names the person.
            AppNotification::query()->whereIn('type', ['quotes.decided', 'quotes.expiring'])->where('data->url', "/quotes/{$quote->id}")->delete();
            // Not part of the sealed content; past the guard of the model on purpose.
            (clone $versions)->update(['decided_name' => null, 'decision_note' => null]);
            $quote->forceFill(['title' => $quote->number])->save();
        }
    }
}
