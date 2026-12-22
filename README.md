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

## Timeouts

`timeout` in `CallOptions` and in `OperationHandle::wait()` bounds only network calls; the first token fetch and endpoint resolution are not counted in it.

## License

MIT, see [LICENSE](LICENSE). Generated code includes material from cloudapi, see [NOTICE](NOTICE).
