# Releasing

Releases are made by `.github/workflows/release.yml`. The owner steps in only when a run is red. Agents never push tags and never act on Packagist.

## One-time setup

- In the `yc-sdk/php` repository settings add the secret `YC_SA_KEY` (the whole authorized key JSON) and the variable `YC_FOLDER_ID`. Use the same service account (role `vpc.privateAdmin`) and folder as the rust and js SDKs, unless they are set at the organization level.
- The quota `vpc.networks.count` (2 per cloud by default) is shared by the three smoke workflows.
- Add a repository ruleset that blocks update and deletion of tags `v*` (Settings, Rules, Rulesets). The pipeline only creates tags, so it is not affected.
- The Packagist package and its GitHub hook already exist. To check the hook, open the repository settings, Webhooks, and look for a successful Packagist delivery.

## How it works

The workflow runs every Wednesday at 06:00 UTC.

1. `prepare` runs `php tools/codegen/release.php`: it moves `cloudapi/` to its newest tag, runs the harvest and the generator, and compares the result with the last release tag. If nothing in `src/`, `generated/` or `composer.json` differs, the run ends here. Otherwise it picks the version (minor if the public API, `require` or the set of areas breaks, or a commit is marked as breaking, else patch) and commits `chore(release): vX.Y.Z`, pushed to the branch `release/next`. If only already merged changes are released, there is no new commit.
2. `ci` and `smoke` run on that commit.
3. `promote` pushes the commit to `main` together with the tag, atomically.
4. `release` creates the GitHub Release (it is the changelog). `accept` waits for the version on Packagist and installs it from there.
5. `attention` turns the run red if the harvest found missing or stale services. It does not block the release.

A published tag is never moved or deleted. A mistake in a released version means a new version.

GitHub mails a failed scheduled run to whoever last changed the `cron` line. It also disables a scheduled workflow after 60 days without commits: to enable it again, open Actions, Release, Enable workflow, or run `gh workflow enable release.yml`.

## Run it by hand

Actions, Release, Run workflow on `main`. Inputs:

- `dry_run`: everything except `promote`, `release` and `accept`. A run on any other branch is always a dry run. A dry run still pushes `release/next`.
- `minor`: release a minor version even if no break is detected. It does nothing if there is nothing to release.

To see which version the current tree would get, without changing anything:

```sh
php tools/codegen/release.php --check
```

## Breaking behavior

A change in `src/` that breaks behavior but not signatures is not detected by the API comparison. Mark its commit as breaking with `!` after the type or scope, as in `fix(core)!: retry only idempotent calls`. A commit so marked that touches `src/`, `generated/` or `composer.json` makes the next release a minor. Only the subject is read, not a `BREAKING CHANGE:` footer. A squash merge takes the subject of the only commit or, with several commits, the PR title: check the subject in the merge dialog.

If the mark was forgotten, start Release with `minor` right after the merge, and again if that run fails.

## When it is red

| Failed job | State | What to do |
| --- | --- | --- |
| `prepare`: harvest `FAIL`, generation, API comparison | `main` is untouched | Read the run summary, fix through a PR, start a new run |
| `ci`, `smoke` | `main` is untouched, the commit is in `release/next` | The same. After a one-off network failure Re-run failed jobs is enough, as long as `main` has not moved |
| `promote` rejected | `main` moved ahead, nothing is released | Start a new run or wait for the next week |
| `release` | The tag exists, the package is out | Re-run failed jobs |
| `accept` | The tag exists, Packagist does not show the version | Press Update on the package page, then Re-run failed jobs |
| `attention` | The release is out, if there was one | Fix `overrides.json` through a PR |
| The run ended "cancelled": GitHub keeps only one pending run per concurrency group, so a second Smoke started by hand can cancel the waiting one of the release | `main` is untouched | Start a new run |

"Start a new run" means Run workflow, not "Re-run": a re-run keeps the workflow files of the old commit.

## Missing and stale services

The `attention` job and the run summary list the harvest lines. Fix them in `tools/codegen/endpoints/overrides.json` (keys sorted, 2-space indent), run `composer harvest && composer generate`, commit everything and open a PR. `composer harvest` exits 0 when no line is left.

- `MISSING <service>`: a service that has no address, or does not answer at its address. Its client throws `EndpointException` or its calls fail with `UNIMPLEMENTED`; `endpointOverrides` is the user's workaround. Add a rule to `prefixes` (service or package prefix to an endpoint id or `host:port`) if you know a working address, else add the service to `unreachable` with the reason and the date.
- `STALE <service>`: a service listed in `unreachable` answers. Remove its `unreachable` entry. If the line has `candidates`, add a rule to `prefixes` as well; with several candidates, or an `unreachable` key that covers services which still do not answer, check before you choose.

The `missing` section of `harvested.json` is written by the harvest: do not edit it.

## Leaked networks

A cancelled or failed smoke can leave a network behind. Its name starts with `yc-sdk-example-` and it has the label `yc-sdk-example`.

```sh
yc vpc network list --folder-id <id>
yc vpc network delete <network id>
```
