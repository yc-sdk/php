# yc-sdk/php

Evergreen Yandex Cloud SDK for PHP: one Composer package, `yc-sdk/yc-sdk`, generated from
[yandex-cloud/cloudapi](https://github.com/yandex-cloud/cloudapi).

## Installation

```sh
composer require yc-sdk/yc-sdk
```

PHP 8.3 or newer (64-bit) with the [`grpc`](https://github.com/grpc/grpc/tree/master/src/php) extension:

```sh
pie install grpc/grpc-php-ext   # or: pecl install grpc
```

### Docker

Compiling `ext-grpc` takes 10 to 20 minutes. Build it in its own layer before `COPY` of the application, so Docker caches it.

Debian (`php:8.3-cli`):

```dockerfile
FROM php:8.3-cli
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip zlib1g-dev \
    && rm -rf /var/lib/apt/lists/* \
    && MAKEFLAGS="-j$(nproc)" pecl install grpc \
    && docker-php-ext-enable grpc
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
COPY . .
RUN composer install --no-dev --optimize-autoloader
```

Alpine (`php:8.3-cli-alpine`); `libstdc++` and `libgcc` stay at runtime:

```dockerfile
FROM php:8.3-cli-alpine
RUN apk add --no-cache libstdc++ libgcc \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS linux-headers zlib-dev \
    && MAKEFLAGS="-j$(nproc)" pecl install grpc \
    && docker-php-ext-enable grpc \
    && apk del .build-deps
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
COPY . .
RUN composer install --no-dev --optimize-autoloader
```

## Quickstart

```php
<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use YcSdk\Sdk;
use YcSdk\Vpc\V1\NetworkClient;

$folderId = getenv('YC_FOLDER_ID') ?: throw new RuntimeException('set YC_FOLDER_ID');
// Credentials: YC_IAM_TOKEN, YC_SERVICE_ACCOUNT_KEY_FILE or the metadata service.
$sdk = new Sdk();
$networks = new NetworkClient($sdk);
foreach ($networks->listAll(folderId: $folderId) as $network) {
    echo $network->getId(), ' ', $network->getName(), PHP_EOL;
}
```

Set `YC_FOLDER_ID`. Credentials come from `YC_IAM_TOKEN`, `YC_SERVICE_ACCOUNT_KEY_FILE` or the metadata service of a VM.

## Versioning

The 0.x line: API stability is not promised. Breaking changes come from the cloudapi protos and only in minor versions; `composer require` pins the current minor line. Call methods with named arguments only. The changelog is GitHub Releases.

## Known issues

On PHP 8.5+, `ext-grpc` segfaults at process exit ([grpc/grpc#42242](https://github.com/grpc/grpc/issues/42242), [grpc/grpc#44014](https://github.com/grpc/grpc/issues/44014)). Workaround: set `ZEND_DONT_UNLOAD_MODULES=1`. php-fpm is affected too: workers crash on exit.

## Development

```sh
git clone --recurse-submodules https://github.com/yc-sdk/php.git
cd php
composer install
composer test
composer lint
```

## Removing unused areas

The package ships every API area. To delete the ones you do not use, add this to your **root** `composer.json`
(Composer runs `scripts` of the root package only):

```json
{
  "scripts": { "pre-autoload-dump": "YcSdk\\Composer\\Cleanup::removeUnusedAreas" },
  "extra": { "yc-sdk/yc-sdk": ["compute", "serverless"] }
}
```

Names are the cloudapi folder names. The listed areas, their dependencies and the core stay; other area directories
are deleted from `vendor/yc-sdk/yc-sdk` on every autoload dump. An unknown name fails the script and lists the valid ones.
To get areas back, fix the list in `extra` (or remove the block) and run `composer reinstall yc-sdk/yc-sdk`.
A package installed from source (with `.git`) is not cleaned; the script only warns.

## Timeouts

`timeout` in `CallOptions` and in `OperationHandle::wait()` bounds the call (for `wait()`, the whole wait including polling sleeps), except token fetching/refresh and endpoint resolution.

## Endpoints

Service endpoints ship with the SDK: the map comes from go-sdk and `ApiEndpointService.List` and is verified by a probe. `endpointOverrides` is needed only for private installations and for services without a public address; for such a service the client constructor throws `EndpointException`.

## License

MIT, see [LICENSE](LICENSE). Generated code includes material from cloudapi, see [NOTICE](NOTICE).
