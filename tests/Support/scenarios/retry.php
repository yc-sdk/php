<?php

declare(strict_types=1);

use YcSdk\Tests\Support\ServerCall;

return [
    '/test.Retry/FailN' => static function (ServerCall $call): void {
        if ($call->attempt() <= (int) ($call->metadata()['x-fail'][0] ?? 0)) {
            $call->finish(14, 'try again');

            return;
        }
        $call->write((string) $call->read());
        $call->finish();
    },
    '/test.Retry/Internal' => static function (ServerCall $call): void {
        $call->finish(13, 'boom');
    },
];
