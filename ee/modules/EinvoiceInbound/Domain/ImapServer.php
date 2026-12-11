<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Domain;

/**
 * Opens a connection to a mail server: always encrypted with a checked
 * certificate, always port 993, and only to public addresses, so the name a
 * person enters never leads into the network of the server.
 */
class ImapServer
{
    private const int PORT = 993;

    public function open(string $host): Imap
    {
        $context = stream_context_create(['ssl' => ['peer_name' => $host, 'verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true]]);
        foreach (array_slice($this->addresses($host), 0, 3) as $address) {
            // The address that was checked, not the name, which could lead elsewhere the second time.
            $stream = @stream_socket_client('tls://'.(str_contains($address, ':') ? "[{$address}]" : $address).':'.self::PORT, $code, $message, 15, STREAM_CLIENT_CONNECT, $context);
            if ($stream !== false) {
                return new Imap($stream);
            }
        }

        throw new MailboxUnreachable('mail_connect');
    }

    /** @return list<string> */
    private function addresses(string $host): array
    {
        $found = gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (is_string($record['ipv6'] ?? null)) {
                $found[] = $record['ipv6'];
            }
        }
        if (config('services.einvoice_inbound.private_hosts') !== true) {
            $found = array_filter($found, fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false);
        }

        return $found === [] ? throw new MailboxUnreachable('mail_host') : array_values($found);
    }
}
