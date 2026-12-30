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
    '/test.Echo/Garbage' => static function (ServerCall $call): void {
        $call->read();
        $call->write("\x0a\x05ab"); // truncated field
        $call->finish(0, '', ['x-server-trace-id' => ['st']]);
    },
    '/test.Echo/Fail' => static function (ServerCall $call): void {
        $call->finish(5, 'nf', ['x-server-trace-id' => ['st']]);
    },
];
