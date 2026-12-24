# Testing

## When CI runs what

| Trigger | What runs |
|---|---|
| Pull request that changes only documentation (not `docs/user`, `docs/admin`, `docs/api` or the release notes) | Static checks and the secret and code scan |
| Every other pull request | Static checks, tests on MariaDB, PostgreSQL and SQLite, plain hosting profile, browser tests, security scan, e-invoice validation |
| Run workflow by hand, and every release tag | Everything, also MySQL and PHP 8.5, release ZIP, plain hosting install, Docker stack, performance, attack scan |
| Weekly on `main` | Dependency audit, scan of the Docker files and of the image |

The `gate` job fails when any job of the run failed or was cancelled; it is the one check to require for a merge.
The tier is chosen by `.github/scripts/resolve-tier.sh`; `.github/scripts/selftest.sh` checks its rules and runs in CI.
The labels `test:standard` and `test:full` make a documentation pull request run the tests; a label counts from the next push on.

## Kinds of tests

| Kind | Where |
|---|---|
| Unit and integration | `tests/` and `modules/<Key>/tests` (Pest), `resources/js` and `modules/<Key>/resources/js` (Vitest) |
| Regression | Beside the module it concerns. A fix is done only with a test that failed before it, named after the backlog or finding number |
| End to end | `tests/e2e` (Playwright on Chromium; Bosnian, and right to left in Arabic) |
| Security | Permission and tenant tests in Pest, `tests/dast` (attack scan), Gitleaks, Semgrep |
| Performance | `tests/performance` |
| Upgrade | `tests/upgrade`. A migration is never rolled back in production: the way back is the backup |

Coverage of `app` and `modules` has to reach 85 percent.

## Locally

`composer install && npm ci`, then `php vendor/bin/pest --parallel`, `npm test`, `npm run build && npx playwright test`.
To stop secrets before they are committed, once: `pip install pre-commit && pre-commit install`.

A release also needs the manual checks of `docs/qa/CHECKLIST.md` and the QA report from `docs/qa/TEMPLATE.md`.
