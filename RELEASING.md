# Releasing

Owner's runbook for a manual release. Agents never push tags and never act on Packagist.

## One-time setup

- In the `yc-sdk/php` repository settings add the secret `YC_SA_KEY` (the whole authorized key JSON) and the variable `YC_FOLDER_ID`. Use the same service account (role `vpc.privateAdmin`) and folder as the rust and js SDKs, unless they are set at the organization level.
- The quota `vpc.networks.count` (2 per cloud by default) is shared by the three smoke workflows.
- The Packagist package and its GitHub hook already exist. To check the hook, open the repository settings, Webhooks, and look for a successful Packagist delivery.

## Before a release

1. Run Actions, Endpoints, on `main`; the run must be green (its Diff step runs `if: always()`, so a failed harvest leaves an empty diff that reads as "no change"). The workflow commits nothing: it writes `git diff --stat` to the run summary. If the diff in the run summary lists changed files, run `composer harvest && composer generate` locally, commit both results on a branch, open a PR and merge it before tagging.
2. CI on `main` is green.
3. Run Actions, Smoke, Run workflow on `main` with an empty `version`. It must be green.

## Release candidate

```sh
git tag v0.1.0-rc.0 <sha>
git push origin v0.1.0-rc.0
```

`<sha>` is the commit the smoke ran on. Check that `v0.1.0-rc.0` appears on the Packagist package page. If it does not appear within a few minutes, press Update on the package page.

Then run Actions, Smoke, Run workflow with `version` `0.1.0-rc.0`. Green means the release candidate is accepted.

## Release

Tag `v0.1.0` on the same commit or a later one (a later one: repeat "Before a release").

```sh
git tag v0.1.0 <sha>
git push origin v0.1.0
```

Check that `v0.1.0` appears on Packagist as above, then run Actions, Smoke, Run workflow with `version` `0.1.0`. Write the GitHub Release `v0.1.0` by hand: what is included.

## Rules

- A published tag is never moved or deleted. A mistake in a released version means a new version.
- Agents do not push tags.

## Leaked networks

A cancelled or failed smoke can leave a network behind. Its name starts with `yc-sdk-example-` and it has the label `yc-sdk-example`.

```sh
yc vpc network list --folder-id <id>
yc vpc network delete <network id>
```
