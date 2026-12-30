<?php

declare(strict_types=1);

// Usage: php release.php <out-dir> [--minor]    prepare the release and commit it, never push
//        php release.php --check [--base=<rev>] print the next version and the reasons, change nothing

use YcSdk\Codegen\Release;
use YcSdk\Codegen\ReleasePrepare;

ini_set('memory_limit', '2G'); // two API dumps of the whole SDK
ini_set('display_errors', 'stderr'); // stdout goes to $GITHUB_OUTPUT
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

$args = array_slice($argv, 1);
$check = ($args[0] ?? null) === '--check';
$usage = $check
    ? count($args) > 2 || (isset($args[1]) && !str_starts_with($args[1], '--base='))
    : count($args) < 1 || count($args) > 2 || str_starts_with($args[0], '-') || (isset($args[1]) && $args[1] !== '--minor');
if ($usage) {
    fwrite(STDERR, "usage: php release.php <out-dir> [--minor]\n       php release.php --check [--base=<rev>]\n");
    exit(2);
}

try {
    $release = new ReleasePrepare($root);
    if ($check) {
        $tag = $release->lastTag();
        $base = isset($args[1]) ? substr($args[1], strlen('--base=')) : $tag;
        $reasons = $release->decide($base)['reasons'];
        $kind = $reasons === [] ? 'patch' : 'minor';
        echo 'v', Release::next($tag, $reasons !== []), " ({$kind}), compared with {$base}\n";
        foreach ($reasons as $reason) {
            echo "- {$reason}\n";
        }
    } else {
        $result = $release->prepare($args[0], isset($args[1]));
        echo 'release=', $result['release'] ? 'true' : 'false', "\n";
        echo 'attention=', $result['attention'] ? 'true' : 'false', "\n";
        if (isset($result['version'])) {
            echo "version={$result['version']}\n";
        }
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
