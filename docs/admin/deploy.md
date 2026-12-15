# Deploying a release with GitHub Actions

For operators who update their own Projektrack server from GitHub. The update itself is `deploy/docker/projektrack update` ([Updates](docker.md#updates)); the workflow `.github/workflows/deploy.yml` only brings a signed release to the server and starts it there. Works from any computer with `gh`, or from the Actions tab in the browser; nothing secret is needed on the computer.

## In short

| What | How |
|---|---|
| Staging | Automatic: publishing a release (`deploy/release/approve.sh`) updates staging. Pre-releases do not, nor do tags older than the workflow (up to v0.14.0): start those by hand with `target=staging`. |
| Production | `gh workflow run deploy -R PROJEKTRA/projektrack -f version=vX.Y.Z -f target=production`, then approve the run. |
| Only check | `gh workflow run deploy -R PROJEKTRA/projektrack -f version=vX.Y.Z -f target=check` |
| Follow a run | `gh run watch -R PROJEKTRA/projektrack` |

Production is refused by the server unless staging already runs the same release. Running a release that already runs changes nothing.

## What a run does

1. Downloads `SHA256SUMS`, `SHA256SUMS.sig` and `projektrack-X.Y.Z.image.txt` of the published release.
2. Copies them with SSH to `/srv/deploy/projektra/projektrack/X.Y.Z/` on the server, as a deploy user that may only run `sudo deploy`.
3. Runs `sudo deploy projektrack X.Y.Z provjera|staging|produkcija` (check, staging, production). On the server this verifies the signature with the running version and runs `./projektrack update` in the staging or live instance: backup, snapshot, maintenance mode, migration, health check, rollback on failure. Detached from the SSH session: a lost connection neither stops nor rolls back the update.
4. Passes the token of the run (`packages: read`) on stdin, only to pull the image of this release. It is not stored on the server.

A release whose `compose.yaml` or other host files changed is not covered: copy those files from the release ZIP by hand first, as in [Preparing a server](server.md).

## One-time setup

Server (as the administrator): a deploy user with its own SSH key, allowed by `AllowUsers` and allowed by sudo to run only `/usr/local/sbin/deploy`; the handler `/usr/local/lib/deploy/projektra/projektrack/deploy` runs as the instance owner. Keep the private key in your password manager.

GitHub, environments `staging` and `production` (replace the placeholders):

```
gh api -X PUT repos/PROJEKTRA/projektrack/environments/staging
gh api -X PUT repos/PROJEKTRA/projektrack/environments/production
foreach ($e in 'staging','production') {
  cmd /c "gh secret set DEPLOY_SSH_KEY -R PROJEKTRA/projektrack -e $e < %USERPROFILE%\.ssh\<deploy key>"
  gh variable set DEPLOY_HOST -R PROJEKTRA/projektrack -e $e -b '203.0.113.10'
  gh variable set DEPLOY_USER -R PROJEKTRA/projektrack -e $e -b '<deploy user>'
  gh variable set DEPLOY_KNOWN_HOSTS -R PROJEKTRA/projektrack -e $e -b '203.0.113.10 ssh-ed25519 AAAA...'
}
```

Take the `known_hosts` line from a connection you verified, not from an unverified `ssh-keyscan`. Then, in Settings, Environments, `production`: add yourself under Required reviewers, so that every production run waits for approval.

## When something fails

- The run log shows the output of `./projektrack update` and the state of both instances.
- On the server: `sudo deploy projektrack status` as the deploy user, or `sudo journalctl -t deploy` as the administrator.
- An interrupted update leaves `.update-state`; see [Updates](docker.md#updates).
