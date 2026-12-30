<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Contracts;

/**
 * Questions another module puts to contacts of a customer, shown on the first page of the portal (S-2000). The portal
 * says who stands there; the module only shows and takes what is for one of these contacts.
 *
 * @phpstan-type PortalQuestion array{id: string, seen: string, seller: string, text: string, until: string, note: string, locale: string, dir: string}
 */
interface PortalQuestions
{
    /**
     * @param  array<string, string>  $contacts  customer => contact, the open ties of the visitor
     * @param  string  $address  of the account: the contact can be somebody else by now, so only what went to this address counts
     * @return list<PortalQuestion> what waits for an answer now
     */
    public function open(array $contacts, string $address): array;

    /**
     * @param  array<string, string>  $contacts
     * @param  string  $seen  as given with the question
     * @param  string  $name  of the account that answers
     */
    public function answer(string $id, array $contacts, string $address, bool $approved, ?string $comment, string $seen, string $name, ?string $ip, ?string $userAgent): void;
}
