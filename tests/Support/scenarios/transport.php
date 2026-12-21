<?php

declare(strict_types=1);

use YcSdk\Tests\Support\ServerCall;

return [
    '/test.Echo/Unary' => static function (ServerCall $call): void {
        $call->write((string) $call->read());
        $call->finish();
    },
    '/test.Echo/Sleep' => static function (ServerCall $call): void {
        $message = (string) $call->read();
        usleep(500_000);
        $call->write($message);
        $call->finish();
    },
    '/test.Echo/Fail' => static function (ServerCall $call): void {
        $call->finish(5, 'nf', ['x-server-trace-id' => ['st']]);
    },
];
