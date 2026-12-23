<?php

declare(strict_types=1);

use YcSdk\Tests\Support\ServerCall;

// a trailer is required: without it ext-grpc reports empty metadata and the status would look client-side
return [
    '/test.v1.Present/Get' => static function (ServerCall $call): void {
        $call->finish(16, 'no auth', ['server' => ['fake']]);
    },
    '/test.v1.Internal/Get' => static function (ServerCall $call): void {
        $call->finish(13, 'boom', ['server' => ['fake']]);
    },
    '/test.v1.Busy/Get' => static function (ServerCall $call): void {
        $call->finish(14, 'busy', ['server' => ['fake']]);
    },
];
