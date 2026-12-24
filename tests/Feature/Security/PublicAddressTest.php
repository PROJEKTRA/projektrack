<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Support\PublicAddress;
use Illuminate\Http\Client\PendingRequest;

/*
 * Requests to addresses people enter go only to the web ports: a service on
 * another port of a public machine is never reached through them.
 */

function publicAddressFor(string $host): PublicAddress
{
    return new class($host) extends PublicAddress
    {
        public function __construct(private readonly string $known) {}

        protected function addresses(string $host): array
        {
            return $host === $this->known ? ['93.184.215.14'] : [];
        }
    };
}

it('gives a client for an address without a port or with the web ports', function (string $url) {
    expect(publicAddressFor('api.example.com')->client($url))->toBeInstanceOf(PendingRequest::class);
})->with([
    'no port' => 'https://api.example.com/hook',
    'port 443' => 'https://api.example.com:443/hook',
    'port 80' => 'https://api.example.com:80/hook',
]);

it('gives no client for any other port', function (string $url) {
    expect(publicAddressFor('api.example.com')->client($url))->toBeNull();
})->with([
    'ssh' => 'https://api.example.com:22/hook',
    'database' => 'https://api.example.com:3306/hook',
    'alternative web port' => 'https://api.example.com:8443/hook',
    'high port' => 'https://api.example.com:65535/hook',
]);

it('still gives no client for a name that does not lead to a public machine', function () {
    expect(publicAddressFor('other.example.com')->client('https://api.example.com/hook'))->toBeNull();
});
