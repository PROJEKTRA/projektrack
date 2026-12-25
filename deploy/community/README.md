# Projektrack, Community edition

Projects, tasks, time tracking, service reports, quotes, invoices with e-invoicing, expenses, absences, customers and bank transactions for companies. It runs on plain web hosting with PHP and a database, in Bosnian, English and German.

Made by PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), [projektra.net](https://projektra.net).

## Use it

Take the signed release ZIP or image, not this source:

- [Plain hosting](docs/admin/plain-hosting.md)
- [Docker Compose](docs/admin/docker.md)
- [Verify a release](docs/admin/releases.md)

The guides for users are in [docs/user](docs/user), and in the program under Help.

## Build it

You need PHP 8.4 with the extensions `bcmath`, `gd`, `intl`, `mbstring`, `sodium`, `zip` and `pdo_sqlite` (or the driver of MariaDB, MySQL or PostgreSQL), Composer and Node 24.

```
composer install
npm ci
cp .env.example .env
php artisan key:generate
php artisan migrate
npm run build
php artisan projektrack:tenant:create --slug=acme --name="Acme" --domain=localhost --admin-email=admin@example.test --admin-name="Admin"
composer run dev
```

## Test it

```
php vendor/bin/pest --parallel
npm test
npx playwright test
```

And the static checks:

```
php vendor/bin/pint --test
php vendor/bin/phpstan analyse --memory-limit=1G
npm run lint
npm run typecheck
```

## How it is built

The core is in `app`, each module in `modules/<Name>` with its own migrations, texts, pages and tests. Modules use one another only through contracts and events. Every function of the pages is in the API too, described in `docs/api/openapi.json`.

The source comes as one commit for each release. It is complete: nothing in it needs the commercial editions, which only add modules.

## Security, contributions, license

- A security problem: [SECURITY.md](SECURITY.md), never a public issue.
- A change: [CONTRIBUTING.md](CONTRIBUTING.md).
- License: [GNU Affero General Public License, version 3](LICENSE). Whoever offers a changed version over a network gives its users the source of it. What the program is built with: [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md).
