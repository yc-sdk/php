<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use YcSdk\Codegen\GeneratorException;
use YcSdk\Codegen\Release;

#[CoversClass(Release::class)]
final class ReleaseTest extends TestCase
{
    public function testLastTag(): void
    {
        self::assertSame('v0.10.0', Release::lastTag(['v0.9.3', 'v0.10.0', 'v0.11.0-rc.0', 'v1.0', 'nightly', 'av0.12.0']));
        self::assertNull(Release::lastTag(['v0.1.0-rc.0', 'x']));
    }

    #[TestWith(['fix(core)!: x', true])]
    #[TestWith(['feat!: x', true])]
    #[TestWith(['fix(core): wow!: x', false])]
    #[TestWith(['chore(release): v0.1.1', false])]
    #[TestWith(['Merge pull request #1 from a/b', false])]
    #[TestWith(['feat: drop x!', false])]
    public function testIsBreaking(string $subject, bool $breaking): void
    {
        self::assertSame($breaking, Release::isBreaking($subject));
    }

    #[TestWith([true, '0.2.0'])]
    #[TestWith([false, '0.1.4'])]
    public function testNext(bool $minor, string $version): void
    {
        self::assertSame($version, Release::next('v0.1.3', $minor));
    }

    public function testRequireReasons(): void
    {
        self::assertSame(
            [
                '`require`: `ext-a` `none` → `*`',
                '`require`: `ext-b` `*` → `none`',
                '`require`: `php` `^8.3` → `^8.4`',
            ],
            Release::requireReasons(
                ['php' => '^8.3', 'ext-b' => '*', 'psr/log' => '^3'],
                ['php' => '^8.4', 'psr/log' => '^3', 'ext-a' => '*'],
            ),
        );
    }

    public function testAttention(): void
    {
        self::assertSame(
            ['MISSING a.B: no address', '     candidates: x:443', 'STALE c.D: answers', '     at y:443'],
            Release::attention([
                'Baseline: HEAD',
                'WARN w.W: timeout',
                '     warn continuation',
                'MISSING a.B: no address',
                '     candidates: x:443',
                'FAIL f.F: broken',
                '     fail continuation',
                'STALE c.D: answers',
                '     at y:443',
                'ok 3',
            ]),
        );
    }

    public function testRaiseExamples(): void
    {
        $json = "{\n    \"require\": {\"yc-sdk/yc-sdk\": \"^0.1\"},\n    \"require-dev\": {\"phpstan/phpstan\": \"^2\"}\n}\n";

        self::assertSame(str_replace('^0.1', '^0.2', $json), Release::raiseExamples($json, '0.2.0'));
    }

    public function testRaiseExamplesWithoutRequirement(): void
    {
        $this->expectException(GeneratorException::class);

        Release::raiseExamples('{"require": {}}', '0.2.0');
    }

    public function testMinorNotes(): void
    {
        self::assertSame(
            <<<'MD'
                Breaking changes:
                - `Compute\V1\InstanceClient::create()`: parameter `platformId` removed

                cloudapi: [v0.157.0 → v0.159.0](https://github.com/yandex-cloud/cloudapi/compare/v0.157.0...v0.159.0)

                Changed areas: compute, mdb, vpc

                Commits:
                - 1a2b3c4 fix(core): …

                MD,
            Release::notes(
                ['`Compute\V1\InstanceClient::create()`: parameter `platformId` removed'],
                'v0.157.0',
                'v0.159.0',
                ['compute', 'mdb', 'vpc'],
                ['1a2b3c4 fix(core): …'],
            ),
        );
    }

    public function testPatchNotes(): void
    {
        self::assertSame(
            "cloudapi: v0.157.0 (unchanged)\n\nChanged areas: core\n",
            Release::notes([], 'v0.157.0', 'v0.157.0', ['core'], []),
        );
        self::assertSame("cloudapi: v0.157.0 (unchanged)\n", Release::notes([], 'v0.157.0', 'v0.157.0', [], []));
    }

    public function testNotesCutReasons(): void
    {
        $reasons = array_map(static fn(int $i): string => "reason {$i}", range(1, 60));

        $notes = Release::notes($reasons, 'v0.1.0', 'v0.1.0', [], []);

        self::assertStringContainsString("- reason 50\n- and 10 more\n\ncloudapi:", $notes);
        self::assertStringNotContainsString('reason 51', $notes);
        self::assertSame(51, substr_count($notes, "\n- "));
    }
}
