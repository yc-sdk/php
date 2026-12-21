<?php

declare(strict_types=1);

use YcSdk\Tests\Support\ServerCall;

return [
    '/test.Echo/Unary' => static function (ServerCall $call): void {
        $call->write((string) $call->read());
        $call->finish();
    },
    '/test.Echo/FailTwice' => static function (ServerCall $call): void {
        if ($call->attempt() <= 2) {
            $call->finish(14, 'try again');

            return;
        }
        $call->write((string) $call->read());
        $call->finish();
    },
    '/test.Echo/Fail' => static function (ServerCall $call): void {
        $call->finish(5, 'nf', ['x-t' => ['1']]);
    },
];
