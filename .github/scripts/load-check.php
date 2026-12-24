<?php

declare(strict_types=1);

// Usage: php load-check.php <consumer project dir>
// Loads every class of the installed yc-sdk/yc-sdk and instantiates every protobuf message (this runs
// GPBMetadata::initOnce() and so pulls in the metadata of other areas, which cleanup may have removed).

$project = $argv[1] ?? null;
if ($project === null || !is_file($project . '/vendor/autoload.php')) {
    fwrite(STDERR, "usage: php load-check.php <project dir with vendor/autoload.php>\n");
    exit(2);
}
ini_set('memory_limit', '-1'); // every class of the SDK stays loaded
require $project . '/vendor/autoload.php';

$pkg = $project . '/vendor/yc-sdk/yc-sdk';
$roots = [$pkg . '/src', $pkg . '/generated/core'];
foreach ($roots as $root) {
    if (!is_dir($root)) {
        fwrite(STDERR, "missing $root\n");
        exit(1);
    }
}
foreach (glob($pkg . '/generated/areas/*', GLOB_ONLYDIR) ?: [] as $area) {
    $roots[] = $area;
}

$failures = [];
$loaded = $messages = 0;
foreach ($roots as $root) {
    // src/ and generated/core map straight to YcSdk\; an area dir maps to YcSdk\<Area>\.
    $prefix = str_contains($root, '/generated/areas/') ? 'YcSdk\\' . basename($root) . '\\' : 'YcSdk\\';
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        \assert($file instanceof SplFileInfo);
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $class = $prefix . str_replace('/', '\\', substr($file->getPathname(), strlen($root) + 1, -4));
        try {
            if (!class_exists($class) && !interface_exists($class) && !enum_exists($class) && !trait_exists($class)) {
                $failures[] = "$class: not loadable";
                continue;
            }
            ++$loaded;
            $ref = new ReflectionClass($class);
            if (!$ref->isAbstract() && $ref->isSubclassOf(Google\Protobuf\Internal\Message::class)) {
                new $class();
                ++$messages;
            }
        } catch (Throwable $e) {
            $failures[] = "$class: " . $e::class . ': ' . $e->getMessage();
        }
    }
}

if ($failures !== []) {
    fwrite(STDERR, count($failures) . " failure(s):\n" . implode("\n", array_slice($failures, 0, 20)) . "\n");
    exit(1);
}
echo "loaded $loaded classes, instantiated $messages messages\n";
