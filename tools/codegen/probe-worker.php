<?php

declare(strict_types=1);

use YcSdk\Codegen\ProbeWorker;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

try {
    $in = $argv[1] ?? '';
    $out = $argv[2] ?? '';
    $input = json_decode((string) file_get_contents($in), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($input) || $out === '') {
        throw new RuntimeException('usage: probe-worker.php <in.json> <out.json>');
    }
    /** @var array{deadline: float, delays: list<float>, rootCert: ?string, jobs: list<array{address: string, path: string}>} $input */
    file_put_contents($out, json_encode(ProbeWorker::run($input), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
