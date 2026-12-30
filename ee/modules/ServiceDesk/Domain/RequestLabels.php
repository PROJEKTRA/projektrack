<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use Modules\Work\Contracts\TimeLabels;

/** Time on a request is named as the customer knows it; the subject of a request only for who asked stays out of the report (S-1905). */
final class RequestLabels implements TimeLabels
{
    public function of(string $issueId): ?array
    {
        $request = ServiceRequest::query()->where('issue_id', $issueId)->first(['number', 'subject', 'only_requester']);

        return $request === null ? null : ['label' => $request->label(), 'title' => $request->only_requester || $request->subject === $request->neutral() ? null : $request->subject];
    }

    public function hint(string $issueId): ?string
    {
        $request = ServiceRequest::query()->where('issue_id', $issueId)->first(['only_requester']);

        return $request === null ? null : (string) __($request->only_requester ? 'servicedesk:time.hint_only' : 'servicedesk:time.hint');
    }
}
