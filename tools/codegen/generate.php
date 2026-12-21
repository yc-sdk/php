<?php

declare(strict_types=1);

use YcSdk\Codegen\Generator;
use YcSdk\Codegen\GeneratorException;
use YcSdk\Codegen\Protoc;

ini_set('memory_limit', '2G');

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

try {
    $api = $root . '/cloudapi';
    if (!is_dir($api . '/yandex')) {
        throw new GeneratorException('cloudapi/ is empty: run git submodule update --init');
    }
    $started = microtime(true);
    $stats = (new Generator(
        Protoc::ensure(__DIR__ . '/protoc.json', __DIR__ . '/.cache'),
        $api,
        [$api . '/third_party/googleapis'],
        $root . '/src',
        $root . '/generated',
        [$root . '/vendor/google/protobuf/src', $root . '/vendor/google/common-protos/src'],
        __DIR__ . '/endpoints',
    ))->run();
    printf("Generated %d areas, %d clients, %d files in %.1f s\n", $stats['areas'], $stats['clients'], $stats['files'], microtime(true) - $started);
} catch (GeneratorException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
