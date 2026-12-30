# yc-sdk/php — agent and contributor rules

Evergreen Yandex Cloud SDK for PHP (Composer package `yc-sdk/yc-sdk`). The master spec is
[docs/spec/2026-12-15-yc-sdk-php-design.md](docs/spec/2026-12-15-yc-sdk-php-design.md) (in Russian),
the single source of requirements. Each subproject (spec §11) gets its own design and plan that
reference it. The whole `docs/` directory is local only (gitignored): the master spec in
`docs/spec/` (the copy to edit) and the designs and plans in `docs/superpowers/`.

## White room (mandatory)

This SDK is a clean-room implementation. You may use ONLY:

- the master spec (`docs/spec/`) and subproject designs/plans written in this repo;
- the protos in the `cloudapi/` submodule (github.com/yandex-cloud/cloudapi);
- public Yandex Cloud documentation (https://yandex.cloud/docs);
- github.com/yandex-cloud/go-sdk (branch `v2`) as a design reference (architectural principles,
  not line-by-line porting), and its `services/endpoints/dynamic_endpoints.go` as data only, for
  harvesting the endpoint map;
- our own github.com/yc-sdk/js and github.com/yc-sdk/rust (`~/oss/yc-sdk/js`, `~/oss/yc-sdk/rust`):
  the owner's clean-room MIT code, including their endpoint data;
- github.com/googleapis/gax-php and github.com/googleapis/google-cloud-php as a design reference for
  a PHP SDK over `ext-grpc` (not line-by-line porting); the documentation of the unused-services
  cleanup script of `aws/aws-sdk-php`, for the idea only;
- documentation of Composer dependencies and of specifications (gRPC A6, protobuf, OpenTelemetry
  semconv for RPC, JWT RFC 7519/7518, RSASSA-PSS RFC 8017, PSR-3, PSR-16, Composer, Packagist).

FORBIDDEN: any unofficial PHP SDK or PHP library for the Yandex Cloud API (source, generated code,
Packagist packages), including `ydb-platform/ydb-php-sdk`; the `yandex-cloud/nodejs-sdk`
repository and any of its forks; the community crates `yandex-cloud`, `yandex-cloud-sdk` and any
other unofficial Rust SDK for Yandex Cloud. Do not open, search, fetch, install or quote them, not
even to "just check". If a task seems to need them, stop and ask the owner.

Every implementer and reviewer subagent prompt MUST include this section verbatim.

## Commands

- Clone with `git clone --recurse-submodules` to get `cloudapi/` (in an existing clone:
  `git submodule update --init`)
- Local toolchain (macOS): `brew install php@8.3`, then with
  `export PATH="/opt/homebrew/opt/php@8.3/bin:$HOME/.local/bin:$PATH"` (the minimum supported PHP
  first): `pecl install grpc`, and Composer from the official installer (checksum-verified) into
  `~/.local/bin`. Run every command below with that `PATH`
- `composer install`: install dev tools (needs `ext-grpc`)
- `composer generate`: regenerate `generated/` (downloads `protoc` into `tools/codegen/.cache`; needs an
  initialized `cloudapi/`; do not run with `ext-protobuf`)
- `composer harvest`: network: downloads the go-sdk endpoint map, snapshots `ApiEndpointService.List` and probes every service without auth (16 processes); writes `tools/codegen/endpoints/harvested.json`. Run `composer generate` after it
- `composer test`: PHPUnit (the first run needs network: the generator tests download `protoc` into
  `tools/codegen/.cache`; it also needs an initialized `cloudapi/`)
- On PHP 8.5+, ext-grpc segfaults at process exit (grpc/grpc#42242): run tests with `ZEND_DONT_UNLOAD_MODULES=1` (CI does)
- `composer lint`: php-cs-fixer (dry run, diff) and PHPStan (level max); CI fails on any finding
- `composer fix`: apply php-cs-fixer
- `php tools/codegen/release.php --check`: print the version the next release would get and why; changes nothing (needs the release tags)
- `php .github/scripts/consumer.php "$(mktemp -d)/c"`: installs the committed `HEAD` like Composer would and checks it (needs network for Composer)

## Conventions

- PHP 8.3 or newer, 64-bit only: `require` has `php`, `php-64bit` and `ext-grpc`. The minimum PHP
  version appears in `require.php` and `config.platform.php` of `composer.json`, the first entry of
  the `test` matrix, the `lint` job and the `consumer` job in `.github/workflows/ci.yml`,
  `.github/workflows/smoke.yml`, `.github/workflows/release.yml`, the toolchain command above and
  `README.md` (including the Docker image tags `php:8.3-cli` and `php:8.3-cli-alpine`). Change all nine together. Policy (spec §8.2): the oldest PHP branch that still gets
  security fixes at SDK release time, raised only together with a 0.x minor bump.
- `composer.lock` is committed and resolved for the minimum PHP (`config.platform.php`).
- Every PHP file starts with `declare(strict_types=1);`. Style: PER-CS via php-cs-fixer.
- The Composer dist archive is `git archive` of the release tag. `.gitattributes` export-ignores
  everything that is not shipped; a new top-level path that is not runtime code gets an
  `export-ignore` line.
- Runtime dependencies (`require`) are limited by spec §8.1; do not add others. `require-dev` and
  the unpublished generator are not covered.
- `tools/codegen/endpoints/overrides.json` is edited by hand (canonical JSON, sorted keys, 2-space indent); `harvested.json` is written only by `composer harvest`
- `generated/` is owned by the generator (`tools/codegen`): never edit it; change the generator, run `composer generate`, commit both. protoc output there is exempt from the `strict_types` and PER-CS rules.
- The protoc version is pinned in `tools/codegen/protoc.json` and matches the minor of `google/protobuf` in `require`: change both together and regenerate.
- Handwritten core in `src/` must not use the top-level names taken by generated code: `Api`, `Endpoint`, `GPBMetadata`, `Iam`, `MapKeySpec`, `Operation`, and area names.
- Tags `v*` are pushed by `release.yml`; agents never push them. Agents never act on Packagist. See `RELEASING.md`.
- `examples/` is a standalone Composer project; its `yc-sdk/yc-sdk` constraint is `^X.Y` of the current minor line and is raised by the release pipeline with each minor release
- Commit messages follow Conventional Commits. A change in `src/` that breaks behavior without changing a signature carries `!` (`fix(core)!: …`): the release pipeline then makes a minor.
