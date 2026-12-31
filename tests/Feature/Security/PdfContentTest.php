<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Documents\Pdf;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Symfony\Component\Process\Process;

/*
 * What people type into a name or a text is only text in a document (R35-200).
 * The PDF library up to 8.3 read "@import url(...)" anywhere in the page, also
 * in escaped text, and the server asked the address in it.
 */

it('asks no address that somebody wrote into a text of a document (R35-200)', function (string $text) {
    // Answers every question and writes a line for each.
    $server = new Process([PHP_BINARY, '-r', '$s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false), "\n"; while ($c = stream_socket_accept($s, -1)) { echo "asked\n"; fwrite($c, "HTTP/1.0 200 OK\r\n\r\n"); fclose($c); }'], timeout: 60);
    $server->start();
    $address = '';
    $server->waitUntil(function (string $type, string $line) use (&$address): bool {
        $address .= $line;

        return str_contains($address, "\n");
    });
    $folder = storage_path('framework/testing/pdf-'.bin2hex(random_bytes(6)));
    File::ensureDirectoryExists($folder);
    File::put($folder.'/text.blade.php', '<p>{{ $text }}</p>');
    View::addNamespace('pdfcontent', $folder);
    try {
        $pdf = app(TenantContext::class)->run(Tenant::factory()->create(), fn (): string => app(Pdf::class)->render(
            'pdfcontent::text', ['text' => str_replace('{server}', trim($address), $text)], 'en', 'Text',
        ));
        usleep(200_000);
        expect($pdf)->toStartWith('%PDF-')->and($server->getOutput())->toBe($address);
    } finally {
        $server->stop(0);
        File::deleteDirectory($folder);
    }
})->with([
    'a style sheet with url()' => ['Company @import url(http://{server}/a.css); Ltd'],
    'a style sheet without url()' => ['Company @import http://{server}/a.css; Ltd'],
    'another protocol' => ['Company @import url(gopher://{server}/a.css); Ltd'],
]);
