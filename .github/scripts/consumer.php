<?php

declare(strict_types=1);

// Usage: php .github/scripts/consumer.php <dir> [--version=X.Y.Z | --packagist=<version>]
// Installs the committed HEAD (git archive) the way a Composer consumer would, then checks the result.
// --packagist installs that exact version from Packagist instead of the archive.
// <dir> must be empty or missing and outside the repository. It keeps <dir>/full and <dir>/vpc.

const ALLOWLIST = ['php', 'php-64bit', 'ext-grpc', 'ext-openssl', 'google/protobuf', 'google/common-protos', 'grpc/grpc', 'psr/log', 'psr/simple-cache'];

function fail(string $msg): never
{
    fwrite(STDERR, "FAIL: $msg\n");
    exit(1);
}

/**
 * @param list<string> $argv
 */
function run(array $argv, ?string $cwd = null): string
{
    // stderr goes to a file: no pipe deadlock, and callers get a clean stdout.
    $errFile = tmpfile() ?: throw new RuntimeException('cannot create a temp file');
    $p = proc_open($argv, [1 => ['pipe', 'w'], 2 => $errFile], $pipes, $cwd);
    if (!\is_resource($p)) {
        throw new RuntimeException('cannot start ' . $argv[0]);
    }
    $out = (string) stream_get_contents($pipes[1]);
    $code = proc_close($p);
    rewind($errFile);
    $err = (string) stream_get_contents($errFile);
    if ($code !== 0) {
        throw new RuntimeException(implode(' ', $argv) . " exited $code\n$out$err");
    }

    return $out;
}

/**
 * @return array<mixed>
 */
function jsonDecode(string $s): array
{
    $v = json_decode($s, true, flags: JSON_THROW_ON_ERROR);
    \assert(\is_array($v));

    return $v;
}

function ltrim_v(string $v): string
{
    return str_starts_with($v, 'v') ? substr($v, 1) : $v;
}

function check(string $what, callable $fn): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        fail("$what\n" . $e->getMessage());
    }
    echo "ok $what\n";
}

$repo = realpath(__DIR__ . '/../..');
\assert($repo !== false);
$dirArg = null;
$version = null;
$packagist = null;
foreach (\array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--version=')) {
        $version = substr($a, 10);
    } elseif (str_starts_with($a, '--packagist=')) {
        $packagist = substr($a, 12);
    } elseif ($dirArg === null && !str_starts_with($a, '--')) {
        $dirArg = $a;
    } else {
        fail("unknown argument $a");
    }
}
if ($dirArg === null) {
    fail('usage: php .github/scripts/consumer.php <dir> [--version=X.Y.Z | --packagist=<version>]');
}
if ($packagist !== null && $version !== null) {
    fail('--version and --packagist are mutually exclusive');
}
if ($packagist === '') {
    fail('--packagist needs a version');
}

// Guards: absolute path, not inside the repository, empty or missing.
$dir = str_starts_with($dirArg, '/') ? $dirArg : getcwd() . '/' . $dirArg;
$dir = rtrim($dir, '/');
$parent = $dir;
while (!file_exists($parent)) {
    $parent = \dirname($parent);
}
$real = realpath($parent) . substr($dir, \strlen($parent));
if ($real === $repo || str_starts_with($real, $repo . '/')) {
    fail("$dirArg is inside the repository");
}
if (is_dir($real) && (scandir($real) ?: []) !== ['.', '..']) {
    fail("$dirArg is not empty");
}
if (file_exists($real) && !is_dir($real)) {
    fail("$dirArg is not a directory");
}
$dir = $real;
if (run(['git', 'status', '--porcelain', '--untracked-files=no'], $repo) !== '') {
    fwrite(STDERR, "warning: uncommitted changes are not packaged: the package comes from HEAD; examples/ and the check scripts from the working tree\n");
}

$zipUrl = null;
if ($packagist === null) {
    $examples = jsonDecode((string) file_get_contents($repo . '/examples/composer.json'));
    $constraint = $examples['require']['yc-sdk/yc-sdk'] ?? '';
    if ($version === null) {
        if (!preg_match('/^\^(\d+)\.(\d+)$/', (string) $constraint, $m)) {
            fail("examples/composer.json: yc-sdk/yc-sdk constraint must be ^X.Y, got '$constraint'");
        }
        $version = "$m[1].$m[2].0";
    }

    if (!mkdir($dir . '/dist', 0777, true) && !is_dir($dir . '/dist') || !mkdir($dir . '/repo', 0777, true)) {
        fail("cannot create directories in $dir");
    }
    $zip = $dir . '/dist/yc-sdk.zip';
    $zipUrl = 'file://' . $zip;
    run(['git', 'archive', '--format=zip', '-o', $zip, 'HEAD'], $repo);

    $za = new ZipArchive();
    if ($za->open($zip) !== true || ($raw = $za->getFromName('composer.json')) === false) {
        fail('composer.json not found in the archive');
    }
    $za->close();
    $pkgJson = ['version' => $version, 'dist' => ['type' => 'zip', 'url' => $zipUrl, 'shasum' => sha1_file($zip)]] + jsonDecode($raw);
    file_put_contents($dir . '/repo/packages.json', json_encode(['packages' => ['yc-sdk/yc-sdk' => [$version => $pkgJson]]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
} else {
    $version = $packagist;
    if (!is_dir($dir) && !mkdir($dir, 0777, true)) {
        fail("cannot create $dir");
    }
}

foreach (['full', 'vpc'] as $name) {
    $p = "$dir/$name";
    mkdir($p);
    foreach (['composer.json', 'phpstan.neon.dist', ...array_map('basename', glob($repo . '/examples/*.php') ?: [])] as $f) {
        copy("$repo/examples/$f", "$p/$f");
    }
    if ($zipUrl !== null) {
        run(['composer', 'config', 'repositories.local', 'composer', 'file://' . $dir . '/repo'], $p);
    }
    if ($name === 'vpc') {
        run(['composer', 'config', 'scripts.pre-autoload-dump', 'YcSdk\Composer\Cleanup::removeUnusedAreas'], $p);
        run(['composer', 'config', '--json', 'extra.yc-sdk/yc-sdk', '["vpc"]'], $p);
    }
    $cmd = $packagist === null ? ['install'] : ['require', 'yc-sdk/yc-sdk:' . $packagist];
    check("$name: composer $cmd[0]", fn() => run(['composer', ...$cmd, '--no-interaction', '--no-progress'], $p));
}

foreach (['full', 'vpc'] as $name) {
    check("$name: yc-sdk/yc-sdk $version from " . ($zipUrl ?? 'Packagist'), function () use ($dir, $name, $version, $zipUrl): void {
        $installed = jsonDecode((string) file_get_contents("$dir/$name/vendor/composer/installed.json"));
        foreach ($installed['packages'] as $pkg) {
            if ($pkg['name'] === 'yc-sdk/yc-sdk') {
                if (ltrim_v($pkg['version'] ?? '') !== ltrim_v($version) || ($zipUrl !== null && ($pkg['dist']['url'] ?? null) !== $zipUrl)) {
                    throw new RuntimeException('installed version ' . ($pkg['version'] ?? '?') . ', dist ' . ($pkg['dist']['url'] ?? '?'));
                }

                return;
            }
        }
        throw new RuntimeException('yc-sdk/yc-sdk is not installed');
    });
}

check('full: dependency tree within the allowlist', function () use ($dir): void {
    $tree = jsonDecode(run(['composer', 'show', '--tree', '--no-dev', '--format=json'], "$dir/full"));
    $roots = $tree['installed'] ?? [];
    // A dev branch is listed twice (its branch-alias and dev-main): both have the same requires.
    if (array_unique(array_column($roots, 'name')) !== ['yc-sdk/yc-sdk']) {
        throw new RuntimeException('expected the single root yc-sdk/yc-sdk, got ' . implode(', ', array_column($roots, 'name')));
    }
    $extra = array_diff(array_column($roots[0]['requires'] ?? [], 'name'), ALLOWLIST);
    if ($extra !== []) {
        throw new RuntimeException('dependencies outside the allowlist: ' . implode(', ', $extra));
    }
});

foreach (['full', 'vpc'] as $name) {
    check("$name: phpstan on the examples", fn() => run(['vendor/bin/phpstan', 'analyse', '--no-progress'], "$dir/$name"));
    check("$name: load-check", fn() => print run([PHP_BINARY, __DIR__ . '/load-check.php', "$dir/$name"]));
}

check('vpc: areas Vpc kept, Compute removed', function () use ($dir): void {
    $areas = "$dir/vpc/vendor/yc-sdk/yc-sdk/generated/areas";
    if (!is_dir("$areas/Vpc") || file_exists("$areas/Compute")) {
        throw new RuntimeException('cleanup result is wrong: ' . implode(', ', scandir($areas) ?: []));
    }
});

echo "consumer check passed, projects in $dir\n";
