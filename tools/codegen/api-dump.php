<?php

declare(strict_types=1);

// Usage: php api-dump.php <package-dir> <out.json>
// Dumps the public API of a package directory. One process per package: two packages declare the same
// class names. Dependencies come from the repository's vendor/.

use YcSdk\Codegen\ApiDump;

if ($argc !== 3) {
    fwrite(STDERR, "usage: php api-dump.php <package-dir> <out.json>\n");
    exit(2);
}
[, $dir, $out] = $argv;

ini_set('memory_limit', '2G'); // every class of the SDK stays loaded
ini_set('display_errors', 'stderr');
require dirname(__DIR__, 2) . '/vendor/autoload.php';

if (is_file($out)) {
    unlink($out); // a stale dump must not survive a failed run
}
// A fatal error (a class that cannot be declared, out of memory) exits with 255 by itself.
register_shutdown_function(static function (): void {
    if (((error_get_last()['type'] ?? 0) & (E_ERROR | E_COMPILE_ERROR)) !== 0) {
        exit(1);
    }
});
$roots = ApiDump::ROOTS; // read now: inside the loader ApiDump would load through itself
spl_autoload_register(static function (string $class) use ($dir, $roots): void {
    if (!str_starts_with($class, 'YcSdk\\')) {
        return;
    }
    $path = str_replace('\\', '/', substr($class, strlen('YcSdk\\'))) . '.php';
    foreach ($roots as $root) {
        if (is_file("{$dir}/{$root}/{$path}")) {
            require_once "{$dir}/{$root}/{$path}";

            return;
        }
    }
}, prepend: true);

try {
    $json = json_encode(ApiDump::package($dir), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (file_put_contents($out, $json) !== strlen($json)) {
        if (is_file($out)) {
            unlink($out);
        }
        throw new RuntimeException("cannot write {$out}");
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
