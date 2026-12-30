<?php

declare(strict_types=1);

use Google\Protobuf\StringValue;
use YcSdk\Tests\Support\ServerCall;

$str = static fn(string $s): string => (new StringValue())->setValue($s)->serializeToString();
$val = static function (string $bytes): string {
    $m = new StringValue();
    $m->mergeFromString($bytes);

    return $m->getValue();
};

return [
    '/test.S/Three' => static function (ServerCall $call) use ($str): void {
        $call->read();
        foreach (['1', '2', '3'] as $s) {
            $call->write($str($s));
        }
        $call->finish();
    },
    '/test.S/TwoThenFail' => static function (ServerCall $call) use ($str): void {
        $call->read();
        $call->write($str('1'));
        $call->write($str('2'));
        $call->finish(13, 'boom');
    },
    '/test.S/FailTraced' => static function (ServerCall $call): void {
        $call->read();
        $call->finish(13, 'boom', [], ['x-server-trace-id' => ['st1']]);
    },
    '/test.S/Cancelled' => static function (ServerCall $call): void {
        $call->read();
        $call->finish(1, 'cancelled by server');
    },
    '/test.S/Sum' => static function (ServerCall $call) use ($str, $val): void {
        $sum = 0;
        while (($m = $call->read()) !== null) {
            $sum += strlen($val($m));
        }
        $call->write($str((string) $sum));
        $call->finish();
    },
    '/test.S/Echo' => static function (ServerCall $call): void {
        while (($m = $call->read()) !== null) {
            $call->write($m);
        }
        $call->finish();
    },
    '/test.S/Garbage' => static function (ServerCall $call): void {
        $call->read();
        $call->write("\x0a\x05ab"); // truncated field
        $call->finish();
    },
    '/test.S/Fail9' => static function (ServerCall $call): void {
        $call->read();
        $call->finish(9, 'pre');
    },
    '/test.S/Unary' => static function (ServerCall $call): void {
        $call->write((string) $call->read());
        $call->finish();
    },
    '/test.S/Infinite' => static function (ServerCall $call) use ($str): void {
        $call->read();
        // Writes to a cancelled call do not fail in ext-grpc and the server is synchronous (cannot poll
        // for cancellation), so "infinite" is bounded: ~0.3 s, then finish() reports `cancelled` via RECV_CLOSE_ON_SERVER.
        for ($i = 0; $i < 30; ++$i) {
            $call->write($str('x'));
            usleep(10_000);
        }
    },
    '/speechkit.stt.v3.AsyncRecognizer/GetRecognition' => static function (ServerCall $call): void {
        $call->read();
        $call->finish(14, 'down');
    },
];
