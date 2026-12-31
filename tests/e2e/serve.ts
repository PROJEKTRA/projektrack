/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { execFileSync, spawn } from 'node:child_process';
import {
    closeSync,
    existsSync,
    openSync,
    readFileSync,
    statSync,
} from 'node:fs';
import { createServer, request } from 'node:http';
import type { IncomingMessage, ServerResponse } from 'node:http';
import { extname, join, normalize, resolve } from 'node:path';

/*
 * Web server of the browser tests (playwright.config.ts): a fresh SQLite
 * database with the synthetic users of database/seeders/E2eSeeder.php, then
 * PHP's built-in server with Laravel's router script. Playwright starts the
 * server before any global setup, so seeding happens here.
 *
 * A small proxy in front adds the headers public/.htaccess sets on Apache to
 * static files, so the crawl (S-0988) sees what a visitor of a real
 * installation sees. Responses of the application pass through untouched.
 *
 *   node tests/e2e/serve.ts <port>
 */

const port = Number(process.argv[2] ?? '8123');
const phpPort = port + 1;
const database = process.env.DB_DATABASE;
const publicDir = resolve('public');

// The "Header always set" lines of public/.htaccess, read from the file itself,
// so a change there shows in the crawl.
const STATIC_HEADERS: Record<string, string> = Object.fromEntries(
    [
        ...readFileSync(join(publicDir, '.htaccess'), 'utf8').matchAll(
            /^\s*Header\s+always\s+set\s+(\S+)\s+"([^"]*)"/gim,
        ),
    ].map((match) => [match[1].toLowerCase(), match[2]]),
);

if (!database) {
    throw new Error('DB_DATABASE must name the browser test database.');
}

if ((process.env.DB_CONNECTION ?? 'sqlite') === 'sqlite') {
    closeSync(openSync(database, 'w'));
}

// The browser tests of the commercial modules need a license, and the keys that sign one are part of the
// release: no variable adds one. So this server reads a configuration of its own, to which E2eSeeder adds
// the public key it made for this run. The file is ignored by Git and no other command reads it.
// The performance test measures pages of commercial modules too.
if ((process.env.E2E_SEEDER ?? 'PerformanceSeeder') === 'PerformanceSeeder') {
    process.env.APP_CONFIG_CACHE = 'database/e2e.sqlite.config';
    execFileSync('php', ['artisan', 'config:cache', '--no-interaction'], {
        stdio: 'inherit',
    });
}

// The budget holds for the Docker reference setup (NFR-PERF-02), which caches the routes when it starts
// (deploy/docker/entrypoint.sh). Without it every request reads the 1,500 routes again.
if (process.env.E2E_SEEDER === 'PerformanceSeeder') {
    process.env.APP_ROUTES_CACHE = 'database/e2e.sqlite.routes';
    execFileSync('php', ['artisan', 'route:cache', '--no-interaction'], {
        stdio: 'inherit',
    });
}

execFileSync(
    'php',
    [
        'artisan',
        'migrate:fresh',
        `--seeder=${process.env.E2E_SEEDER ?? 'E2eSeeder'}`,
        '--force',
        '--no-interaction',
    ],
    { stdio: 'inherit' },
);

// On Windows PHP's built-in server cuts answers above 64 KB off now and then (64,512 bytes, then a
// reset after 20 seconds): the texts of a page went missing. There each request runs in php-cgi.
const windows = process.platform === 'win32';

// The router script takes the current directory as the public directory.
const php = windows
    ? null
    : spawn(
          'php',
          [
              '-S',
              `127.0.0.1:${phpPort}`,
              '../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php',
          ],
          { cwd: 'public', stdio: 'inherit' },
      );

/** One request in a PHP process of its own, as a web server does it over CGI. */
function runCgi(incoming: IncomingMessage, outgoing: ServerResponse): void {
    const url = incoming.url ?? '/';
    const env: NodeJS.ProcessEnv = {
        ...process.env,
        GATEWAY_INTERFACE: 'CGI/1.1',
        SERVER_PROTOCOL: 'HTTP/1.1',
        SERVER_NAME: '127.0.0.1',
        SERVER_PORT: String(port),
        REMOTE_ADDR: '127.0.0.1',
        REDIRECT_STATUS: '200',
        REQUEST_METHOD: incoming.method,
        REQUEST_URI: url,
        QUERY_STRING: url.includes('?') ? url.slice(url.indexOf('?') + 1) : '',
        DOCUMENT_ROOT: publicDir,
        SCRIPT_NAME: '/index.php',
        SCRIPT_FILENAME: join(publicDir, 'index.php'),
        CONTENT_TYPE: incoming.headers['content-type'] ?? '',
        CONTENT_LENGTH: incoming.headers['content-length'] ?? '',
    };
    for (const [name, value] of Object.entries(incoming.headers)) {
        env[`HTTP_${name.toUpperCase().replaceAll('-', '_')}`] = String(value);
    }

    const cgi = spawn('php-cgi', [], {
        cwd: publicDir,
        env,
        stdio: ['pipe', 'pipe', 'inherit'],
    });
    const parts: Buffer[] = [];
    cgi.stdout.on('data', (part: Buffer) => parts.push(part));
    // The browser may leave, and PHP may answer without reading the whole body.
    cgi.stdin.on('error', () => {});
    cgi.on('error', (error) => {
        console.error(`php-cgi: ${error.message}`);
        outgoing.writeHead(502);
        outgoing.end();
    });
    cgi.on('close', () => {
        const answer = Buffer.concat(parts);
        const split = answer.indexOf('\r\n\r\n');
        if (outgoing.headersSent) {
            return;
        }
        if (split < 0) {
            outgoing.writeHead(502);
            outgoing.end();

            return;
        }
        let status = 200;
        const headers: Record<string, string[]> = {};
        for (const line of answer
            .subarray(0, split)
            .toString('latin1')
            .split('\r\n')) {
            const colon = line.indexOf(':');
            const name = line.slice(0, colon).toLowerCase();
            const value = line.slice(colon + 1).trim();
            if (name === 'status') {
                status = Number.parseInt(value, 10);
            } else {
                (headers[name] ??= []).push(value);
            }
        }
        outgoing.writeHead(status, headers);
        outgoing.end(answer.subarray(split + 4));
    });
    incoming.pipe(cgi.stdin);
}

function isStaticFile(url: string): boolean {
    let path: string;
    try {
        path = decodeURIComponent(new URL(url, 'http://x').pathname);
    } catch {
        // A malformed path is no file; the application answers it.
        return false;
    }
    const file = normalize(join(publicDir, path));

    return (
        path !== '/' &&
        file.startsWith(publicDir) &&
        !file.endsWith('.php') &&
        existsSync(file) &&
        statSync(file).isFile()
    );
}

// Types of the static files in public/, as a web server sends them.
const TYPES: Record<string, string> = {
    '.css': 'text/css; charset=UTF-8',
    '.js': 'text/javascript; charset=UTF-8',
    '.json': 'application/json',
    '.svg': 'image/svg+xml',
    '.txt': 'text/plain; charset=UTF-8',
    '.woff2': 'font/woff2',
    '.ico': 'image/x-icon',
    '.png': 'image/png',
};

const proxy = createServer((incoming, outgoing) => {
    // Static files straight from the disk: PHP's built-in server on Windows
    // cuts them off (ERR_CONTENT_LENGTH_MISMATCH), so no page would load there.
    const url = incoming.url ?? '/';
    if (
        (incoming.method === 'GET' || incoming.method === 'HEAD') &&
        isStaticFile(url)
    ) {
        const file = normalize(
            join(
                publicDir,
                decodeURIComponent(new URL(url, 'http://x').pathname),
            ),
        );
        const body = readFileSync(file);
        outgoing.writeHead(200, {
            ...STATIC_HEADERS,
            'Content-Type':
                TYPES[extname(file).toLowerCase()] ??
                'application/octet-stream',
            'Content-Length': String(body.length),
        });
        outgoing.end(incoming.method === 'HEAD' ? undefined : body);

        return;
    }

    if (windows) {
        runCgi(incoming, outgoing);

        return;
    }

    const upstream = request(
        {
            host: '127.0.0.1',
            port: phpPort,
            method: incoming.method,
            path: incoming.url,
            // One connection per request: a kept-alive one blocks PHP's
            // built-in server on Windows, which serves one connection at a time.
            agent: false,
            headers: { ...incoming.headers, connection: 'close' },
        },
        (response) => {
            const headers = { ...response.headers };
            if (isStaticFile(incoming.url ?? '/')) {
                Object.assign(headers, STATIC_HEADERS);
                delete headers['x-powered-by'];
            }
            outgoing.writeHead(response.statusCode ?? 502, headers);
            response.pipe(outgoing);
        },
    );
    upstream.on('error', () => {
        if (outgoing.headersSent) {
            outgoing.destroy();

            return;
        }
        outgoing.writeHead(502);
        outgoing.end();
    });
    incoming.pipe(upstream);
});

proxy.listen(port, '127.0.0.1');

for (const signal of ['SIGINT', 'SIGTERM'] as const) {
    process.on(signal, () => (php ? php.kill(signal) : process.exit(0)));
}

php?.on('exit', (code) => process.exit(code ?? 0));
