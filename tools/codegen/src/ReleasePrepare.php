<?php

declare(strict_types=1);

namespace YcSdk\Codegen;

/**
 * Prepares a release in a clean checkout (weekly design §4.2): newest cloudapi tag, harvest, generate,
 * version, notes and the release commit. It never pushes. Nobody watches the run, so whatever cannot
 * be checked is an error.
 *
 * @phpstan-import-type Dump from ApiDiff
 */
final class ReleasePrepare
{
    private readonly string $root;

    /** @var list<string> */
    private readonly array $harvest;

    /** @var list<string> */
    private readonly array $generate;

    /** @var list<string> */
    private readonly array $apiDump;

    /** @var resource */
    private readonly mixed $log;

    /**
     * @param list<string>|null $harvest argv
     * @param list<string>|null $generate argv
     * @param resource|null $log where the output of harvest and generate is copied to; null: stderr
     * @param list<string>|null $apiDump argv before `<package-dir> <out.json>`
     */
    public function __construct(string $root, ?array $harvest = null, ?array $generate = null, mixed $log = null, ?array $apiDump = null)
    {
        $this->root = realpath($root) ?: throw new GeneratorException("{$root} is not a directory");
        $this->harvest = $harvest ?? [PHP_BINARY, dirname(__DIR__) . '/harvest.php'];
        $this->generate = $generate ?? [PHP_BINARY, dirname(__DIR__) . '/generate.php'];
        $this->log = $log ?? STDERR;
        $this->apiDump = $apiDump ?? [PHP_BINARY, dirname(__DIR__) . '/api-dump.php'];
    }

    /** The newest release tag reachable from HEAD. */
    public function lastTag(): string
    {
        return Release::lastTag(self::lines($this->git('tag', '--merged', 'HEAD')))
            ?? throw new GeneratorException('no release tag v0.X.Y is reachable from HEAD');
    }

    /**
     * Why the working tree cannot be a patch of $base, and which areas differ.
     *
     * @return array{reasons: list<string>, areas: list<string>}
     */
    public function decide(string $base): array
    {
        $tmp = sys_get_temp_dir() . '/ycrelease' . bin2hex(random_bytes(6));
        if (!mkdir($tmp . '/base', 0700, true)) {
            throw new GeneratorException("cannot create {$tmp}");
        }
        try {
            $this->git('archive', '--format=tar', "--output={$tmp}/base.tar", $base);
            self::exec(['tar', '-xf', "{$tmp}/base.tar", '-C', "{$tmp}/base"]);

            $reasons = Release::requireReasons(self::requirements("{$tmp}/base"), self::requirements($this->root));

            $baseAreas = self::areaNames("{$tmp}/base");
            $removed = [];
            foreach (glob("{$tmp}/base/generated/areas/*", GLOB_ONLYDIR) ?: [] as $path) {
                if (!is_dir($this->root . '/generated/areas/' . basename($path))) {
                    $removed[] = $path;
                    $reasons[] = 'area `' . ($baseAreas[basename($path)] ?? strtolower(basename($path))) . '` removed';
                }
            }

            $started = [$this->startDump("{$tmp}/base", "{$tmp}/base.json"), $this->startDump($this->root, "{$tmp}/tree.json")];
            [$old, $new] = [self::dump($started[0]), self::dump($started[1])];
            if (is_string($new)) {
                throw new GeneratorException("cannot dump the API of the working tree: {$new}");
            }
            if (is_array($old)) {
                foreach ($removed as $path) {
                    foreach (self::classes($path) as $class) {
                        unset($old[$class]); // the area is one reason, not one per class
                    }
                }
                array_push($reasons, ...ApiDiff::breaks($old, $new));
            } elseif ($reasons !== []) {
                $reasons[] = 'API was not compared: ' . strtok($old, "\n");
            } else {
                throw new GeneratorException("cannot dump the API of {$base}: {$old}");
            }
            // Only now: like --minor, a marked commit does not excuse a base whose API dump fails.
            array_push($reasons, ...$this->breakingCommits($base));

            return ['reasons' => $reasons, 'areas' => $this->changedAreas($base, self::areaNames($this->root) + $baseAreas)];
        } finally {
            self::exec(['rm', '-rf', $tmp]);
        }
    }

    /** @return list<string> one reason per commit since $base that ships and is marked as breaking */
    private function breakingCommits(string $base): array
    {
        $log = $this->git('log', '--no-merges', '--format=%h %s', "{$base}..HEAD", '--', 'src', 'generated', 'composer.json');
        $reasons = [];
        foreach (self::lines($log) as $line) {
            [$sha, $subject] = explode(' ', $line, 2) + [1 => ''];
            if (Release::isBreaking($subject)) {
                $reasons[] = "commit {$sha}: {$subject}";
            }
        }

        return $reasons;
    }

    /** @return array{release: bool, version?: string, attention: bool} */
    public function prepare(string $outDir, bool $minor): array
    {
        $out = $this->outDir($outDir);
        $attention = $failures = [];
        try {
            $tag = $this->lastTag();
            // Explicit: status.showUntrackedFiles=no must not hide a file that `git add -A` would commit.
            if ($this->git('status', '--porcelain', '--untracked-files=normal') !== '') {
                throw new GeneratorException('the working tree is not clean; to reset it: git restore --staged --worktree . && git submodule update; remove or ignore untracked files');
            }
            $to = $this->updateCloudapi();

            [$code, $output] = $this->script($this->harvest);
            if ($code !== 0 && $code !== 2) {
                $failures = Release::failures($output);

                throw self::failed($this->harvest, $code);
            }
            if ($code === 2) {
                $attention = Release::attention($output)
                    ?: throw new GeneratorException('composer harvest exited 2 without a MISSING or STALE line');
                self::put("{$out}/attention.md", implode("\n", $attention) . "\n");
            }
            [$code] = $this->script($this->generate);
            if ($code !== 0) {
                throw self::failed($this->generate, $code);
            }
            $this->git('add', '-A');

            if ($this->unchanged($tag, 'src', 'generated', 'composer.json')) {
                self::summary($out, "Nothing to release since {$tag} (cloudapi {$to})\n", $attention);

                return ['release' => false, 'attention' => $attention !== []];
            }

            ['reasons' => $reasons, 'areas' => $areas] = $this->decide($tag);
            if ($minor) {
                $reasons[] = 'requested manually';
            }
            $version = Release::next($tag, $reasons !== []);
            if ($this->git('tag', '--list', "v{$version}") !== '') {
                throw new GeneratorException("tag v{$version} already exists");
            }
            if ($reasons !== []) {
                $examples = $this->root . '/examples/composer.json';
                self::put($examples, Release::raiseExamples(self::get($examples), $version));
                $this->git('add', '-A');
            }

            $from = $this->cloudapiName($tag);
            $commits = array_values(array_filter(
                self::lines($this->git('log', '--no-merges', '--format=%h %s', "{$tag}..HEAD")),
                static fn(string $line): bool => preg_match('/^\S+ chore\(release\)/', $line) !== 1,
            ));
            self::put("{$out}/notes.md", Release::notes($reasons, $from, $to, $areas, $commits));

            if (!$this->unchanged('HEAD')) {
                $this->git('commit', '--quiet', '-m', "chore(release): v{$version}", '-m', "cloudapi {$from} → {$to}");
            }
            $kind = $reasons !== [] ? 'minor' : 'patch';
            $notes = Release::notes($reasons, $from, $to, $areas, $commits, PHP_INT_MAX);
            self::summary($out, "## v{$version} ({$kind})\n\n{$notes}", $attention);

            return ['release' => true, 'version' => $version, 'attention' => $attention !== []];
        } catch (\Throwable $e) {
            $text = "release.php failed: {$e->getMessage()}\n";
            if ($failures !== []) {
                $text .= "\n### Harvest failures\n\n```\n" . implode("\n", $failures) . "\n```\n";
            }
            try {
                self::summary($out, $text, $attention);
            } catch (GeneratorException $unwritten) {
                fwrite($this->log, $unwritten->getMessage() . "\n"); // the first error is the one to report
            }

            throw $e;
        }
    }

    private function outDir(string $dir): string
    {
        // Refuse before mkdir: resolve the nearest existing parent, as .github/scripts/consumer.php does.
        $path = rtrim(str_starts_with($dir, '/') ? $dir : getcwd() . '/' . $dir, '/');
        $parent = $path;
        while (!file_exists($parent)) {
            $parent = dirname($parent);
        }
        $rest = substr($path, strlen($parent));
        if (preg_match('~(^|/)\.\.(/|$)~', $rest) === 1) {
            throw new GeneratorException("{$dir}: `..` after a directory that does not exist");
        }
        if (str_starts_with(realpath($parent) . '/' . ltrim($rest, '/') . '/', "{$this->root}/")) {
            throw new GeneratorException("{$dir} is inside the repository");
        }
        if (!is_dir($dir) && !mkdir($dir, 0777, true)) {
            throw new GeneratorException("cannot create {$dir}");
        }
        $out = (string) realpath($dir);
        foreach (['notes.md', 'attention.md'] as $stale) {
            if (is_file("{$out}/{$stale}")) {
                unlink("{$out}/{$stale}");
            }
        }

        return $out;
    }

    /** @return string the newest tag of cloudapi, now checked out */
    private function updateCloudapi(): string
    {
        // Without its own .git, git -C cloudapi would work on this repository.
        if (!file_exists($this->root . '/cloudapi/.git')) {
            throw new GeneratorException('cloudapi/ is not initialized: run git submodule update --init');
        }
        $this->git('-C', 'cloudapi', 'fetch', '--quiet', '--tags', 'origin');
        $tags = self::lines($this->git('-C', 'cloudapi', 'tag', '--list', '--sort=-version:refname'));
        $tag = self::firstVersion($tags)
            ?? throw new GeneratorException('cloudapi has no version tag');
        [$code] = self::exec(['git', '-C', $this->root . '/cloudapi', 'merge-base', '--is-ancestor', 'HEAD', "refs/tags/{$tag}"], ok: [0, 1]);
        if ($code !== 0) {
            throw new GeneratorException("cloudapi {$tag} is not a descendant of the current cloudapi commit");
        }
        $this->git('-C', 'cloudapi', 'checkout', '--quiet', '--detach', "refs/tags/{$tag}");

        return $tag;
    }

    /** The tag of the cloudapi commit recorded in $base, or its short SHA. */
    private function cloudapiName(string $base): string
    {
        if (preg_match('/^160000 commit ([0-9a-f]+)/', $this->git('ls-tree', $base, 'cloudapi'), $match) !== 1) {
            throw new GeneratorException("{$base} has no cloudapi submodule");
        }
        $tags = self::lines($this->git('-C', 'cloudapi', 'tag', '--points-at', $match[1], '--sort=-version:refname'));

        return self::firstVersion($tags) ?? substr($match[1], 0, 7);
    }

    /** @param list<string> $tags newest first */
    private static function firstVersion(array $tags): ?string
    {
        foreach ($tags as $tag) {
            if (preg_match('/^v\d+\.\d+\.\d+$/D', $tag) === 1) {
                return $tag;
            }
        }

        return null;
    }

    /** Whether the index equals $rev, in $paths if any are given. */
    private function unchanged(string $rev, string ...$paths): bool
    {
        $command = ['git', '-C', $this->root, 'diff', '--cached', '--quiet', $rev, '--', ...array_values($paths)];

        return self::exec($command, ok: [0, 1])[0] === 0;
    }

    /**
     * @param array<string, string> $names directory under generated/areas => area
     * @return list<string> areas that differ from $base, and `core` for handwritten and shared code
     */
    private function changedAreas(string $base, array $names): array
    {
        $files = self::lines(
            $this->git('diff', '--name-only', '--no-renames', $base, '--', 'src', 'generated')
            . $this->git('ls-files', '--others', '--exclude-standard', '--', 'src', 'generated'),
        );
        $areas = [];
        foreach ($files as $file) {
            if (preg_match('~^generated/areas/([^/]+)/~', $file, $match) === 1) {
                $areas[] = $names[$match[1]] ?? strtolower($match[1]);
            } elseif (str_starts_with($file, 'src/') || str_starts_with($file, 'generated/core/')) {
                $areas[] = 'core';
            }
        }
        $areas = array_values(array_unique($areas));
        sort($areas, SORT_STRING);

        return $areas;
    }

    /**
     * Starts api-dump.php, so that both sides are dumped at the same time.
     *
     * @return array{resource, resource, string} process, its output, the dump file
     */
    private function startDump(string $dir, string $file): array
    {
        $log = tmpfile() ?: throw new GeneratorException('cannot create a temporary file');
        $process = proc_open([...$this->apiDump, $dir, $file], [1 => $log, 2 => $log], $pipes);

        return $process !== false ? [$process, $log, $file] : throw new GeneratorException('cannot start api-dump.php');
    }

    /**
     * @param array{resource, resource, string} $started
     * @return Dump|string a string is the error
     */
    private static function dump(array $started): array|string
    {
        [$process, $log, $file] = $started;
        $code = self::wait($process);
        /** @var Dump|null $dump */
        $dump = $code === 0 && is_file($file) ? json_decode(self::get($file), true) : null;
        if (is_array($dump) && $dump !== []) {
            return $dump;
        }
        rewind($log);
        $error = trim((string) stream_get_contents($log));

        return $error !== '' ? $error : "api-dump.php exited {$code} without a usable dump";
    }

    /** @return array<string, string> */
    private static function requirements(string $dir): array
    {
        $composer = json_decode(self::get("{$dir}/composer.json"), true);
        if (!is_array($composer) || !is_array($composer['require'] ?? null)) {
            throw new GeneratorException("{$dir}/composer.json has no readable `require`");
        }

        /** @var array<string, string> */
        return $composer['require'];
    }

    /** @return array<string, string> directory under generated/areas => area */
    private static function areaNames(string $dir): array
    {
        if (!is_file("{$dir}/generated/areas.php")) {
            return [];
        }
        /** @var array<string, array{dir: string}> $areas */
        $areas = require "{$dir}/generated/areas.php";

        return array_flip(array_map(static fn(array $area): string => $area['dir'], $areas));
    }

    /**
     * @param string $area a directory under generated/areas
     * @return list<string> the classes its files declare
     */
    private static function classes(string $area): array
    {
        $classes = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($area, \FilesystemIterator::SKIP_DOTS));
        /** @var \SplFileInfo $file */
        foreach ($files as $file) {
            $path = substr($file->getPathname(), strlen(dirname($area)) + 1, -strlen('.php'));
            $classes[] = 'YcSdk\\' . str_replace('/', '\\', $path);
        }

        return $classes;
    }

    /**
     * Runs harvest or generate, copying its output to the log line by line.
     *
     * @param list<string> $command
     * @return array{int, list<string>} exit code and output lines
     */
    private function script(array $command): array
    {
        // One pipe for both streams: no deadlock.
        // @phpstan-ignore argument.type (the stub does not know the 'redirect' descriptor)
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $this->root);
        if ($process === false) {
            throw new GeneratorException('cannot start ' . implode(' ', $command));
        }
        $lines = [];
        while (($line = fgets($pipes[1])) !== false) {
            fwrite($this->log, $line);
            $lines[] = rtrim($line, "\r\n");
        }
        fclose($pipes[1]);

        return [self::wait($process), $lines];
    }

    /** @param list<string> $command */
    private static function failed(array $command, int $code, string $errors = ''): GeneratorException
    {
        return new GeneratorException(implode(' ', $command) . " exited {$code}" . ($errors === '' ? '' : "\n{$errors}"));
    }

    /**
     * proc_close() alone cannot tell a child killed by signal 2 from one that exited with 2.
     *
     * @param resource $process
     * @return int the exit code; 128 + the signal for a killed child, as a shell reports it
     */
    private static function wait(mixed $process): int
    {
        while (($status = proc_get_status($process))['running']) {
            usleep(10_000);
        }
        proc_close($process);

        return $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'];
    }

    private function git(string ...$args): string
    {
        return self::exec(['git', '-C', $this->root, ...array_values($args)])[1];
    }

    /**
     * @param list<string> $command
     * @param list<int> $ok
     * @return array{int, string} exit code and stdout
     */
    private static function exec(array $command, array $ok = [0]): array
    {
        // stderr goes to a file: no pipe deadlock.
        $errors = tmpfile() ?: throw new GeneratorException('cannot create a temporary file');
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => $errors], $pipes);
        if ($process === false) {
            throw new GeneratorException('cannot start ' . $command[0]);
        }
        $out = (string) stream_get_contents($pipes[1]);
        $code = self::wait($process);
        if (!in_array($code, $ok, true)) {
            rewind($errors);

            throw self::failed($command, $code, (string) stream_get_contents($errors));
        }

        return [$code, $out];
    }

    /** @return list<string> */
    private static function lines(string $output): array
    {
        return array_values(array_filter(explode("\n", $output), static fn(string $line): bool => $line !== ''));
    }

    private static function get(string $file): string
    {
        $content = @file_get_contents($file);

        return $content !== false ? $content : throw new GeneratorException("cannot read {$file}");
    }

    private static function put(string $file, string $content): void
    {
        if (@file_put_contents($file, $content) !== strlen($content)) {
            throw new GeneratorException("cannot write {$file}");
        }
    }

    /** @param list<string> $attention */
    private static function summary(string $out, string $text, array $attention): void
    {
        if ($attention !== []) {
            $text .= "\n### Endpoints need attention\n\n```\n" . implode("\n", $attention) . "\n```\n";
        }
        self::put("{$out}/summary.md", $text);
    }
}
