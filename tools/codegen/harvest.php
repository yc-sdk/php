<?php

declare(strict_types=1);

use YcSdk\Codegen\GeneratorException;
use YcSdk\Codegen\Harvest;
use YcSdk\Codegen\ProbeRunner;

ini_set('memory_limit', '2G');

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

try {
    if (!is_dir($root . '/cloudapi/yandex')) {
        throw new GeneratorException('cloudapi/ is empty: run git submodule update --init');
    }
    exit(Harvest::run($root, new ProbeRunner()));
} catch (GeneratorException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
