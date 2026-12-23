<?php

declare(strict_types=1);

use YcSdk\Tests\Support\ServerCall;

return [
    '/test.v1.Moved/Get' => static function (ServerCall $call): void {
        $call->finish(16, 'no auth', ['server' => ['fake']]);
    },
];
