<?php

declare(strict_types=1);

namespace YcSdk\Codegen;

/** The pure rules of a release (weekly design §6, §7). */
final class Release
{
    /** @param list<string> $tags */
    public static function lastTag(array $tags): ?string
    {
        $releases = array_values(array_filter($tags, static fn(string $tag): bool => preg_match('/^v0\.\d+\.\d+$/D', $tag) === 1));
        usort($releases, static fn(string $a, string $b): int => version_compare($a, $b));

        return $releases === [] ? null : $releases[count($releases) - 1];
    }

    /** Whether Conventional Commits mark the commit as breaking: `type!:` or `type(scope)!:`. */
    public static function isBreaking(string $subject): bool
    {
        return preg_match('/^[a-z]+(\([^()]*\))?!:/i', $subject) === 1;
    }

    public static function next(string $tag, bool $minor): string
    {
        [, $y, $z] = array_map(intval(...), explode('.', $tag)) + [0, 0, 0];

        return $minor ? '0.' . ($y + 1) . '.0' : "0.{$y}." . ($z + 1);
    }

    /**
     * @param array<string, string> $old `require` of composer.json
     * @param array<string, string> $new
     * @return list<string>
     */
    public static function requireReasons(array $old, array $new): array
    {
        $packages = $old + $new;
        ksort($packages, SORT_STRING);
        $reasons = [];
        foreach (array_keys($packages) as $package) {
            $from = $old[$package] ?? 'none';
            $to = $new[$package] ?? 'none';
            if ($from !== $to) {
                $reasons[] = "`require`: `{$package}` `{$from}` → `{$to}`";
            }
        }

        return $reasons;
    }

    /**
     * @param list<string> $output lines of `composer harvest`
     * @return list<string> the MISSING and STALE lines with their continuation lines
     */
    public static function attention(array $output): array
    {
        return self::verdicts($output, 'MISSING', 'STALE');
    }

    /**
     * @param list<string> $output lines of `composer harvest`
     * @return list<string> the FAIL lines with their continuation lines
     */
    public static function failures(array $output): array
    {
        return self::verdicts($output, 'FAIL');
    }

    /**
     * @param list<string> $output
     * @return list<string>
     */
    private static function verdicts(array $output, string ...$levels): array
    {
        $lines = [];
        $keep = false;
        foreach ($output as $line) {
            if (!str_starts_with($line, '     ')) {
                $keep = in_array(strtok($line, ' '), $levels, true);
            }
            if ($keep) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /** Moves the `^X.Y` requirement of the SDK to the line of $version; all other bytes stay. */
    public static function raiseExamples(string $composerJson, string $version): string
    {
        $line = substr($version, 0, (int) strrpos($version, '.'));
        $raised = preg_replace('~("yc-sdk/yc-sdk"\s*:\s*")\^\d+\.\d+(?=")~', "\${1}^{$line}", $composerJson, -1, $count);
        if ($raised === null || $count !== 1) {
            throw new GeneratorException('no single "yc-sdk/yc-sdk": "^X.Y" requirement in the examples composer.json');
        }

        return $raised;
    }

    /**
     * @param list<string> $reasons why the release is a minor one; none for a patch
     * @param list<string> $areas changed areas
     * @param list<string> $commits `<short sha> <subject>`
     */
    public static function notes(array $reasons, string $from, string $to, array $areas, array $commits, int $limit = 50): string
    {
        $sections = [];
        if ($reasons !== []) {
            $shown = array_slice($reasons, 0, $limit);
            if (count($reasons) > $limit) {
                $shown[] = 'and ' . (count($reasons) - $limit) . ' more';
            }
            $sections[] = "Breaking changes:\n- " . implode("\n- ", $shown);
        }
        $sections[] = $from === $to
            ? "cloudapi: {$to} (unchanged)"
            : "cloudapi: [{$from} → {$to}](https://github.com/yandex-cloud/cloudapi/compare/{$from}...{$to})";
        if ($areas !== []) {
            $sections[] = 'Changed areas: ' . implode(', ', $areas);
        }
        if ($commits !== []) {
            $sections[] = "Commits:\n- " . implode("\n- ", $commits);
        }

        return implode("\n\n", $sections) . "\n";
    }
}
