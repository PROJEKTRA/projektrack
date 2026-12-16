# Deployment

Works from any computer with `gh auth login`, or from the Actions tab. Full guide: [docs/admin/deploy.md](docs/admin/deploy.md) ([bs](docs/admin/bs/deploy.md), [de](docs/admin/de/deploy.md)).

| Step | Command |
|---|---|
| 1. Check the signed release, changes nothing | `gh workflow run deploy.yml -R PROJEKTRA/projektrack -f version=vX.Y.Z -f target=check` |
| 2. Staging (automatic when a release is published) | `gh workflow run deploy.yml -R PROJEKTRA/projektrack -f version=vX.Y.Z -f target=staging` |
| 3. Production, after staging was checked; waits for approval on GitHub | `gh workflow run deploy.yml -R PROJEKTRA/projektrack -f version=vX.Y.Z -f target=production` |
| Follow a run | `gh run watch -R PROJEKTRA/projektrack` |

## Rules

- Deploy only on explicit request of the owner. Always staging first; the server refuses production otherwise.
- Only published, signed releases can be deployed (`gh release list -R PROJEKTRA/projektrack`). Signing (`deploy/release/approve.sh`) needs the owner's key and is done only on the owner's computer. See [docs/admin/releases.md](docs/admin/releases.md).
- Before production: all tests green on the release commit, QA report without an open critical, high or medium finding.
- A failed update rolls back on its own. The run log shows the reason and the state of both instances.
- Server configuration, host files and keys are changed only by the server administrator.
- No passwords, keys, tokens or server addresses in this public repository.
