<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use YcSdk\Codegen\GeneratorException;
use YcSdk\Codegen\ReleasePrepare;

/** A repository with one class, one area, a cloudapi submodule and the tag v0.1.0. */
#[CoversClass(ReleasePrepare::class)]
final class ReleasePrepareTest extends TestCase
{
    private const THING = 'src/RelSample/Thing.php';

    private string $tmp;
    private string $root;
    private string $out;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/ycrel' . bin2hex(random_bytes(6));
        $this->root = $this->tmp . '/repo';
        $this->out = $this->tmp . '/out';

        $upstream = $this->init($this->tmp . '/upstream');
        foreach (['v0.1.0', 'v0.2.0'] as $tag) {
            file_put_contents("{$upstream}/api", $tag);
            $this->commit($tag, $upstream);
            $this->git($upstream, 'tag', $tag);
        }

        $this->init($this->root);
        $this->git($this->tmp, 'clone', '-q', $upstream, $this->root . '/cloudapi');
        $this->identify($this->root . '/cloudapi');
        $this->git($this->root . '/cloudapi', 'checkout', '-q', 'v0.1.0');

        $this->write('composer.json', '{"require": {"php": "^8.3"}}');
        $this->write('examples/composer.json', '{"require": {"yc-sdk/yc-sdk": "^0.1"}}');
        $this->thing('public function go(): void {}');
        $this->write('generated/areas.php', "<?php\n\nreturn ['foo' => ['dir' => 'Foo', 'deps' => []]];\n");
        $this->write('generated/areas/Foo/Bar.php', "<?php\n\nnamespace YcSdk\\Foo;\n\nfinal class Bar\n{\n}\n");
        $this->commit('feat: initial');
        $this->git($this->root, 'tag', 'v0.1.0');
    }

    protected function tearDown(): void
    {
        Fixture::rmrf($this->tmp);
    }

    public function testNoChange(): void
    {
        self::assertSame(['reasons' => [], 'areas' => []], $this->release()->decide('v0.1.0'));
    }

    public function testRemovedMethodIsReason(): void
    {
        $this->thing('');

        self::assertSame(
            ['reasons' => ['`RelSample\Thing`: methods removed: go'], 'areas' => ['core']],
            $this->release()->decide('v0.1.0'),
        );
    }

    public function testRemovedAreaIsOneReason(): void
    {
        Fixture::rmrf($this->root . '/generated/areas/Foo');
        $this->write('generated/areas.php', "<?php\n\nreturn [];\n");

        self::assertSame(['reasons' => ['area `foo` removed'], 'areas' => ['foo']], $this->release()->decide('v0.1.0'));
    }

    public function testNewFileMarksItsArea(): void
    {
        $this->write('generated/areas/Foo/Baz.php', "<?php\n\nnamespace YcSdk\\Foo;\n\nfinal class Baz\n{\n}\n");

        self::assertSame(['reasons' => [], 'areas' => ['foo']], $this->release()->decide('v0.1.0'));
    }

    public function testRequireChange(): void
    {
        $this->write('composer.json', '{"require": {"php": "^8.4"}}');

        self::assertSame(['`require`: `php` `^8.3` → `^8.4`'], $this->release()->decide('v0.1.0')['reasons']);
    }

    public function testBreakingCommitIsReason(): void
    {
        $this->thing('public function go(): void { echo 1; }');
        $this->commit('fix(core)!: go prints');
        $sha = trim($this->git($this->root, 'log', '-1', '--format=%h'));

        self::assertSame(["commit {$sha}: fix(core)!: go prints"], $this->release()->decide('v0.1.0')['reasons']);
    }

    public function testBreakingCommitThatShipsNothingIsNoReason(): void
    {
        $this->write('README.md', 'x');
        $this->commit('ci!: elsewhere');

        self::assertSame([], $this->release()->decide('v0.1.0')['reasons']);
    }

    public function testBreakingCommitWithBrokenBaseFails(): void
    {
        $this->breakBase();
        $this->thing('public function go(): void { echo 1; }');
        $this->commit('fix!: go prints');

        $this->expectException(GeneratorException::class);
        $this->expectExceptionMessage('cannot dump the API of v0.1.0');

        $this->release()->decide('v0.1.0');
    }

    public function testBrokenCurrentTreeFails(): void
    {
        $this->write('composer.json', '{"require": {"php": "^8.4"}}');
        $this->thing('public function (');

        $this->expectException(GeneratorException::class);
        $this->expectExceptionMessage('RelSample\Thing');

        $this->release()->decide('v0.1.0');
    }

    public function testBrokenBaseFails(): void
    {
        $this->breakBase();

        $this->expectException(GeneratorException::class);
        $this->expectExceptionMessage('v0.1.0');

        $this->release()->decide('v0.1.0');
    }

    public function testBrokenBaseWithRequireChange(): void
    {
        $this->breakBase();
        $this->write('composer.json', '{"require": {"php": "^8.4"}}');

        $reasons = $this->release()->decide('v0.1.0')['reasons'];

        self::assertCount(2, $reasons);
        self::assertSame('`require`: `php` `^8.3` → `^8.4`', $reasons[0]);
        self::assertStringStartsWith('API was not compared: cannot load YcSdk\RelSample\Thing', $reasons[1]);
    }

    public function testDirtyTreeRefused(): void
    {
        $this->thing('');
        $head = $this->head();
        $thing = file_get_contents($this->root . '/' . self::THING);

        $this->assertPrepareFails('working tree is not clean');

        self::assertSame($head, $this->head());
        self::assertStringEqualsFile($this->root . '/' . self::THING, (string) $thing);
        self::assertStringContainsString('release.php failed: the working tree is not clean', $this->read('summary.md'));
    }

    public function testUntrackedFileRefused(): void
    {
        $this->write('src/RelSample/Stray.php', 'stray');
        $head = $this->head();

        $this->assertPrepareFails('working tree is not clean');

        self::assertSame($head, $this->head());
    }

    public function testHarvestExit2WithoutLines(): void
    {
        $this->thing('public function go(): void {} public function more(): void {}');
        $this->commit('feat: more');
        $head = $this->head();

        try {
            $this->release(harvest: 'echo "WARN w.W: slow\n"; exit(2);')->prepare($this->out, false);
            self::fail('no exception');
        } catch (GeneratorException $e) {
            self::assertStringContainsString('without a MISSING or STALE line', $e->getMessage());
        }

        self::assertSame($head, $this->head());
    }

    public function testSignalledHarvestFails(): void
    {
        // SIGINT is signal 2, which proc_close() alone reports like "exit(2)".
        $harvest = 'echo "MISSING a.B: no address\n"; pcntl_signal(SIGINT, SIG_DFL); posix_kill(getmypid(), SIGINT); sleep(10);';

        $this->expectException(GeneratorException::class);
        $this->expectExceptionMessage('exited 130');

        $this->release(harvest: $harvest)->prepare($this->out, false);
    }

    public function testHarvestFailuresInSummary(): void
    {
        $harvest = 'echo "WARN w.W: slow\nFAIL a.B: broken\n     detail\nMISSING c.D: no address\n"; exit(1);';

        try {
            $this->release(harvest: $harvest)->prepare($this->out, false);
            self::fail('no exception');
        } catch (GeneratorException) {
        }

        self::assertStringEndsWith(
            "exited 1\n\n### Harvest failures\n\n```\nFAIL a.B: broken\n     detail\n```\n",
            $this->read('summary.md'),
        );
    }

    public function testUnwritableSummaryKeepsTheError(): void
    {
        mkdir($this->out . '/summary.md', 0777, true);

        $this->expectException(GeneratorException::class);
        $this->expectExceptionMessage('exited 1');

        $this->release(harvest: 'exit(1);')->prepare($this->out, false);
    }

    #[TestWith(['{}', 'tree'])]
    #[TestWith(['not json', 'tree'])]
    #[TestWith(['{}', 'base'])]
    public function testUnusableDumpFails(string $dump, string $side): void
    {
        $good = '{"A":{"kind":"class","final":true,"abstract":false,"parents":[],"methods":[],"constants":[],"properties":[]}}';
        $script = 'file_put_contents($argv[2], str_ends_with($argv[2], ' . var_export("{$side}.json", true) . ') ? '
            . var_export($dump, true) . ' : ' . var_export($good, true) . ');';

        $this->expectException(GeneratorException::class);
        $this->expectExceptionMessage('without a usable dump');

        $this->release(apiDump: $script)->decide('v0.1.0');
    }

    public function testStaleFilesRemoved(): void
    {
        mkdir($this->out);
        file_put_contents($this->out . '/notes.md', 'old');
        file_put_contents($this->out . '/attention.md', 'old');

        $this->release()->prepare($this->out, false);

        self::assertFileDoesNotExist($this->out . '/notes.md');
        self::assertFileDoesNotExist($this->out . '/attention.md');
    }

    public function testRequestedMinorWithBrokenBaseFails(): void
    {
        $this->breakBase();

        $this->expectException(GeneratorException::class);
        $this->expectExceptionMessage('cannot dump the API of v0.1.0');

        $this->release()->prepare($this->out, true);
    }

    public function testSummaryKeepsAllReasons(): void
    {
        $methods = implode(' ', array_map(static fn(int $i): string => "public function m{$i}(): void {}", range(10, 69)));
        $constants = implode(' ', array_map(static fn(int $i): string => "public const C{$i} = 1;", range(10, 69)));
        $this->thing("{$methods} {$constants}");
        $this->commit('feat: many');
        $this->git($this->root, 'tag', '-f', 'v0.1.0');
        $this->thing('');
        $this->commit('feat: none');

        $this->release()->prepare($this->out, false);

        self::assertStringContainsString("\n- and 11 more\n", $this->read('notes.md'));
        self::assertStringNotContainsString('`C69`', $this->read('notes.md'));
        self::assertStringContainsString('`C69`', $this->read('summary.md'));
        self::assertStringNotContainsString(' more', $this->read('summary.md'));
    }

    public function testNoTag(): void
    {
        $this->git($this->root, 'tag', '-d', 'v0.1.0');

        $this->assertPrepareFails('no release tag');
    }

    public function testNewTagExists(): void
    {
        $this->git($this->root, 'checkout', '-q', '-b', 'other');
        $this->write('README.md', 'other');
        $this->commit('docs: elsewhere');
        $this->git($this->root, 'tag', 'v0.1.1');
        $this->git($this->root, 'checkout', '-q', 'main');
        $this->thing('public function go(): void {} public function more(): void {}');
        $this->commit('feat: more');
        $head = $this->head();

        $this->assertPrepareFails('tag v0.1.1 already exists');

        self::assertSame($head, $this->head());
    }

    #[TestWith(['repo/out/deep'])]
    #[TestWith(['nowhere/../repo/out'])]
    public function testOutDirInsideRepositoryRefused(string $path): void
    {
        try {
            $this->release()->prepare("{$this->tmp}/{$path}", false);
            self::fail('no exception');
        } catch (GeneratorException) {
        }

        self::assertDirectoryDoesNotExist($this->root . '/out');
        self::assertDirectoryDoesNotExist($this->tmp . '/nowhere');
    }

    public function testBotCommit(): void
    {
        $method = 'public function go(): void {} public function more(): void {}';
        $generate = 'file_put_contents(' . var_export(self::THING, true) . ', ' . var_export($this->source($method), true) . ');';

        $result = $this->release(generate: $generate)->prepare($this->out, false);

        self::assertSame(['release' => true, 'version' => '0.1.1', 'attention' => false], $result);
        self::assertSame(
            "chore(release): v0.1.1\n\ncloudapi v0.1.0 → v0.2.0\n\n",
            $this->git($this->root, 'log', '--format=%B', 'v0.1.0..HEAD'),
        );
        self::assertSame('', $this->git($this->root, 'status', '--porcelain'));
        self::assertStringContainsString("\tv0.2.0", $this->git($this->root . '/cloudapi', 'log', '-1', '--format=%h%x09%s'));
        self::assertSame(
            "cloudapi: [v0.1.0 → v0.2.0](https://github.com/yandex-cloud/cloudapi/compare/v0.1.0...v0.2.0)\n\nChanged areas: core\n",
            $this->read('notes.md'),
        );
        self::assertSame("## v0.1.1 (patch)\n\n" . $this->read('notes.md'), $this->read('summary.md'));
        self::assertFileDoesNotExist($this->out . '/attention.md');
    }

    public function testHumanCommitsOnly(): void
    {
        $this->git($this->root . '/cloudapi', 'checkout', '-q', 'v0.2.0');
        $this->commit('chore: bump cloudapi');
        $this->git($this->root, 'tag', '-f', 'v0.1.0');
        $this->thing('public function go(): void {} public function more(): void {}');
        $this->commit('feat(core): more');
        $this->write('README.md', 'x');
        $this->commit('chore(release): not a human one');
        $head = $this->head();

        $result = $this->release()->prepare($this->out, false);

        self::assertSame(['release' => true, 'version' => '0.1.1', 'attention' => false], $result);
        self::assertSame($head, $this->head());
        $sha = trim($this->git($this->root, 'log', '-1', '--format=%h', 'HEAD~1'));
        self::assertSame(
            "cloudapi: v0.2.0 (unchanged)\n\nChanged areas: core\n\nCommits:\n- {$sha} feat(core): more\n",
            $this->read('notes.md'),
        );
    }

    public function testNothingToRelease(): void
    {
        $this->write('README.md', 'changed');
        $this->commit('docs: readme');
        $head = $this->head();

        $result = $this->release()->prepare($this->out, false);

        self::assertSame(['release' => false, 'attention' => false], $result);
        self::assertSame($head, $this->head());
        self::assertSame("Nothing to release since v0.1.0 (cloudapi v0.2.0)\n", $this->read('summary.md'));
        self::assertFileDoesNotExist($this->out . '/notes.md');
    }

    public function testAttention(): void
    {
        $harvest = 'echo "WARN w.W: slow\nMISSING a.B: no address\n     candidates: x:443\n"; exit(2);';

        $result = $this->release(harvest: $harvest)->prepare($this->out, false);

        self::assertSame(['release' => false, 'attention' => true], $result);
        $lines = "MISSING a.B: no address\n     candidates: x:443\n";
        self::assertSame($lines, $this->read('attention.md'));
        self::assertStringContainsString("WARN w.W: slow\n{$lines}", (string) file_get_contents($this->tmp . '/log'));
        self::assertStringEndsWith("### Endpoints need attention\n\n```\n{$lines}```\n", $this->read('summary.md'));
    }

    public function testHarvestFailure(): void
    {
        $head = $this->head();

        try {
            $this->release(harvest: 'echo "FAIL a.B: broken\n"; exit(1);')->prepare($this->out, false);
            self::fail('no exception');
        } catch (GeneratorException $e) {
            self::assertStringContainsString('exited 1', $e->getMessage());
        }

        self::assertSame($head, $this->head());
        self::assertStringStartsWith('release.php failed: ', $this->read('summary.md'));
    }

    public function testGenerateFailure(): void
    {
        $this->expectException(GeneratorException::class);
        $this->expectExceptionMessage('exited 2');

        $this->release(generate: 'exit(2);')->prepare($this->out, false);
    }

    public function testMinorRaisesExamples(): void
    {
        $this->thing('public function go(): void {} public function more(): void {}');
        $this->commit('feat: behaviour');

        $result = $this->release()->prepare($this->out, true);

        self::assertSame(['release' => true, 'version' => '0.2.0', 'attention' => false], $result);
        self::assertSame(
            '{"require": {"yc-sdk/yc-sdk": "^0.2"}}',
            $this->git($this->root, 'show', 'HEAD:examples/composer.json'),
        );
        self::assertStringContainsString("Breaking changes:\n- requested manually\n", $this->read('notes.md'));
        self::assertStringStartsWith("## v0.2.0 (minor)\n\n", $this->read('summary.md'));
    }

    public function testCloudapiNotDescendant(): void
    {
        $cloudapi = $this->root . '/cloudapi';
        file_put_contents($cloudapi . '/api', 'diverged');
        $this->commit('diverged', $cloudapi);
        $this->commit('chore: diverged cloudapi');

        $this->assertPrepareFails('v0.2.0 is not a descendant');
    }

    private function release(string $harvest = '', string $generate = '', ?string $apiDump = null): ReleasePrepare
    {
        file_put_contents($this->tmp . '/api-dump.php', "<?php {$apiDump}");
        file_put_contents($this->tmp . '/harvest.php', "<?php {$harvest}");
        file_put_contents($this->tmp . '/generate.php', "<?php {$generate}");

        $log = fopen($this->tmp . '/log', 'w');
        self::assertIsResource($log);

        return new ReleasePrepare($this->root, [PHP_BINARY, $this->tmp . '/harvest.php'], [PHP_BINARY, $this->tmp . '/generate.php'], $log, $apiDump === null ? null : [PHP_BINARY, $this->tmp . '/api-dump.php']);
    }

    private function assertPrepareFails(string $message): void
    {
        try {
            $this->release()->prepare($this->out, false);
            self::fail('no exception');
        } catch (GeneratorException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    private function breakBase(): void
    {
        $this->thing('public function (');
        $this->commit('feat: broken');
        $this->git($this->root, 'tag', '-f', 'v0.1.0');
        $this->thing('public function go(): void {}');
        $this->commit('fix: repaired');
    }

    private function source(string $body): string
    {
        return "<?php\n\nnamespace YcSdk\\RelSample;\n\nfinal class Thing\n{\n    {$body}\n}\n";
    }

    private function thing(string $body): void
    {
        $this->write(self::THING, $this->source($body));
    }

    private function write(string $path, string $content): void
    {
        $file = $this->root . '/' . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        file_put_contents($file, $content);
    }

    private function read(string $name): string
    {
        return (string) file_get_contents($this->out . '/' . $name);
    }

    private function init(string $dir): string
    {
        mkdir($dir, 0777, true);
        $this->git($dir, 'init', '-q', '-b', 'main');
        $this->identify($dir);

        return $dir;
    }

    private function identify(string $dir): void
    {
        $this->git($dir, 'config', 'user.name', 'Test');
        $this->git($dir, 'config', 'user.email', 'test@example.com');
        $this->git($dir, 'config', 'commit.gpgsign', 'false');
        $this->git($dir, 'config', 'tag.gpgsign', 'false');
    }

    private function commit(string $message, ?string $dir = null): void
    {
        $dir ??= $this->root;
        $this->git($dir, 'add', '-A');
        $this->git($dir, 'commit', '-q', '-m', $message);
    }

    private function head(): string
    {
        return $this->git($this->root, 'rev-parse', 'HEAD');
    }

    private function git(string $dir, string ...$args): string
    {
        $errors = tmpfile();
        self::assertIsResource($errors);
        $process = proc_open(['git', '-C', $dir, ...array_values($args)], [1 => ['pipe', 'w'], 2 => $errors], $pipes);
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $code = proc_close($process);
        rewind($errors);
        self::assertSame(0, $code, implode(' ', $args) . ': ' . stream_get_contents($errors));

        return $out;
    }
}
