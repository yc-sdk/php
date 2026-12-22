<?php

declare(strict_types=1);

namespace YcSdk\Composer;

use Composer\IO\IOInterface;
use Composer\Script\Event;

/**
 * Composer script that deletes unused API areas from the installed package.
 *
 * Wired by the consumer's root composer.json: `scripts.pre-autoload-dump` and
 * `extra["yc-sdk/yc-sdk"]` (list of area names to keep).
 */
final class Cleanup
{
    private const KEY = 'yc-sdk/yc-sdk';

    public static function removeUnusedAreas(Event $event): void
    {
        $vendor = $event->getComposer()->getConfig()->get('vendor-dir');
        self::run(
            \dirname(__DIR__, 2),
            $event->getComposer()->getPackage()->getExtra(),
            $event->getIO(),
            \is_string($vendor) ? $vendor : null,
        );
    }

    /**
     * @internal
     *
     * @param array<array-key, mixed> $extra
     * @param string|null $vendorDir Composer vendor-dir; null (unknown) never deletes
     */
    public static function run(string $root, array $extra, IOInterface $io, ?string $vendorDir = null): void
    {
        if (!\array_key_exists(self::KEY, $extra)) {
            return;
        }
        $listed = $extra[self::KEY];
        if (!\is_array($listed) || !array_is_list($listed) || array_filter($listed, 'is_string') !== $listed) {
            throw new \InvalidArgumentException(
                'extra["' . self::KEY . '"] must be a list of area names (strings), e.g. ["compute", "serverless"].',
            );
        }

        /** @var array<string, array{dir: string, deps: list<string>}> $areas */
        $areas = require $root . '/generated/areas.php';
        $unknown = array_values(array_diff($listed, array_keys($areas)));
        if ($unknown !== []) {
            throw new \InvalidArgumentException(sprintf(
                'Unknown area(s) in extra["%s"]: %s. Valid names: %s.',
                self::KEY,
                implode(', ', $unknown),
                implode(', ', array_keys($areas)),
            ));
        }

        $keep = [];
        $queue = $listed;
        while (($name = array_pop($queue)) !== null) {
            if (!isset($keep[$name])) {
                $keep[$name] = true;
                array_push($queue, ...$areas[$name]['deps']);
            }
        }

        // All checks before the first deletion.
        $dir = static fn(string $name): string => $root . '/generated/areas/' . $areas[$name]['dir'];
        foreach (array_keys($keep) as $name) {
            if (!is_dir($dir($name))) {
                throw new \RuntimeException(sprintf(
                    'Area "%s" was removed earlier. Fix the list in extra["%s"], then run `composer reinstall yc-sdk/yc-sdk`.',
                    $name,
                    self::KEY,
                ));
            }
        }

        // Delete only a copy installed under vendor-dir: a symlinked path repository resolves to the consumer's own tree.
        $realRoot = realpath($root);
        $realVendor = $vendorDir === null ? false : realpath($vendorDir);
        $inVendor = $realRoot !== false && $realVendor !== false
            && str_starts_with($realRoot . \DIRECTORY_SEPARATOR, rtrim($realVendor, \DIRECTORY_SEPARATOR) . \DIRECTORY_SEPARATOR);
        if (file_exists($root . '/.git') || !$inVendor) {
            $io->writeError('<warning>yc-sdk/yc-sdk is installed from source: unused areas are not removed.</warning>');

            return;
        }

        $removed = 0;
        foreach (array_keys($areas) as $name) {
            if (!isset($keep[$name]) && is_dir($dir($name))) {
                self::removeTree($dir($name));
                ++$removed;
            }
        }

        $io->writeError(sprintf(
            'yc-sdk/yc-sdk: kept areas [%s], removed %d.',
            implode(', ', array_keys($keep)),
            $removed,
        ));
    }

    private static function removeTree(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::removeTree($path . '/' . $entry);
                }
            }
            $ok = rmdir($path);
        } else {
            $ok = unlink($path);
        }
        if (!$ok) {
            throw new \RuntimeException('Cannot remove ' . $path);
        }
    }
}
