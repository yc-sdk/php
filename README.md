# yc-sdk/php

Evergreen Yandex Cloud SDK for PHP: one Composer package, `yc-sdk/yc-sdk`, generated from
[yandex-cloud/cloudapi](https://github.com/yandex-cloud/cloudapi). Work in progress, not published yet.

## Requirements

PHP 8.3 or newer (64-bit) with the [`grpc`](https://github.com/grpc/grpc/tree/master/src/php) extension:

```sh
pie install grpc/grpc-php-ext   # or: pecl install grpc
```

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
