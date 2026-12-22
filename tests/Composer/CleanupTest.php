<?php

declare(strict_types=1);

namespace YcSdk\Tests\Composer;

use Composer\Composer;
use Composer\IO\BufferIO;
use Composer\Package\RootPackage;
use Composer\Script\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use YcSdk\Composer\Cleanup;

final class CleanupTest extends TestCase
{
    private const KEY = 'yc-sdk/yc-sdk';

    private string $root;
    private string $vendor;
    private BufferIO $io;

    protected function setUp(): void
    {
        $this->vendor = sys_get_temp_dir() . '/yc-cleanup-' . bin2hex(random_bytes(6));
        $this->root = $this->vendor . '/yc-sdk/yc-sdk';
        mkdir($this->root . '/generated', recursive: true);
        file_put_contents($this->root . '/generated/areas.php', <<<'PHP'
            <?php
            return [
                'a' => ['dir' => 'A', 'deps' => ['b']],
                'b' => ['dir' => 'B', 'deps' => ['c']],
                'c' => ['dir' => 'C', 'deps' => []],
                'd' => ['dir' => 'D', 'deps' => []],
            ];
            PHP);
        foreach (['A', 'B', 'C', 'D'] as $dir) {
            mkdir("{$this->root}/generated/areas/$dir/Sub", recursive: true);
            file_put_contents("{$this->root}/generated/areas/$dir/Sub/F.php", 'x');
        }
        $this->io = new BufferIO();
    }

    protected function tearDown(): void
    {
        self::rmTree($this->vendor);
    }

    private static function rmTree(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $e) {
                if ($e !== '.' && $e !== '..') {
                    self::rmTree("$path/$e");
                }
            }
            rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            unlink($path);
        }
    }

    /** @return list<string> */
    private function present(): array
    {
        return array_values(array_filter(
            ['A', 'B', 'C', 'D'],
            fn(string $d): bool => is_dir("{$this->root}/generated/areas/$d"),
        ));
    }

    public function testNoExtraKeyDoesNothing(): void
    {
        Cleanup::run($this->root, [], $this->io);
        self::assertSame(['A', 'B', 'C', 'D'], $this->present());
        self::assertSame('', $this->io->getOutput());
    }

    public function testKeepsListedAndTransitiveDeps(): void
    {
        Cleanup::run($this->root, [self::KEY => ['a']], $this->io, $this->vendor);
        self::assertSame(['A', 'B', 'C'], $this->present());
        self::assertStringContainsString('kept areas [a, b, c]', $this->io->getOutput());
    }

    public function testDuplicateAndDependencyNamesAreFine(): void
    {
        Cleanup::run($this->root, [self::KEY => ['a', 'a', 'b']], $this->io, $this->vendor);
        self::assertSame(['A', 'B', 'C'], $this->present());
    }

    public function testEmptyListKeepsOnlyCore(): void
    {
        Cleanup::run($this->root, [self::KEY => []], $this->io, $this->vendor);
        self::assertSame([], $this->present());
        self::assertStringContainsString('kept areas [], removed 4', $this->io->getOutput());
    }

    public function testSymlinkInsideAreaIsNotFollowed(): void
    {
        $target = $this->vendor . '-target';
        mkdir($target);
        file_put_contents($target . '/keep.txt', 'x');
        symlink($target, $this->root . '/generated/areas/D/link');

        try {
            Cleanup::run($this->root, [self::KEY => ['a']], $this->io, $this->vendor);
            self::assertSame(['A', 'B', 'C'], $this->present());
            self::assertFileExists($target . '/keep.txt');
        } finally {
            self::rmTree($target);
        }
    }

    public function testIdempotent(): void
    {
        Cleanup::run($this->root, [self::KEY => ['a']], $this->io, $this->vendor);
        Cleanup::run($this->root, [self::KEY => ['a']], $this->io, $this->vendor);
        self::assertSame(['A', 'B', 'C'], $this->present());
    }

    public function testUnknownName(): void
    {
        try {
            Cleanup::run($this->root, [self::KEY => ['a', 'zzz']], $this->io, $this->vendor);
            self::fail('expected exception');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('zzz', $e->getMessage());
            self::assertStringContainsString('a, b, c, d', $e->getMessage());
        }
        self::assertSame(['A', 'B', 'C', 'D'], $this->present());
    }

    /** @return array<string, array{mixed}> */
    public static function notLists(): array
    {
        return ['string' => ['a'], 'map' => [['x' => 'a']], 'ints' => [[1]]];
    }

    #[DataProvider('notLists')]
    public function testNotAList(mixed $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Cleanup::run($this->root, [self::KEY => $value], $this->io, $this->vendor);
    }

    public function testRemovedEarlierFailsBeforeDeleting(): void
    {
        self::rmTree($this->root . '/generated/areas/C');
        try {
            Cleanup::run($this->root, [self::KEY => ['a']], $this->io, $this->vendor);
            self::fail('expected exception');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('composer reinstall yc-sdk/yc-sdk', $e->getMessage());
        }
        self::assertContains('D', $this->present());
    }

    public function testSourceInstallSkipped(): void
    {
        touch($this->root . '/.git');
        Cleanup::run($this->root, [self::KEY => ['a']], $this->io, $this->vendor);
        self::assertSame(['A', 'B', 'C', 'D'], $this->present());
        self::assertStringContainsString('source', $this->io->getOutput());
    }

    public function testOutsideVendorSkipped(): void
    {
        $other = $this->vendor . '2';
        mkdir($other);
        try {
            // sibling with a common name prefix must not count as inside vendor-dir
            Cleanup::run($this->root, [self::KEY => ['a']], $this->io, $other);
            self::assertSame(['A', 'B', 'C', 'D'], $this->present());
            self::assertStringContainsString('source', $this->io->getOutput());
        } finally {
            rmdir($other);
        }
    }

    public function testUnknownVendorSkipped(): void
    {
        Cleanup::run($this->root, [self::KEY => ['a']], $this->io);
        self::assertSame(['A', 'B', 'C', 'D'], $this->present());
    }

    public function testEventWiring(): void
    {
        $repo = \dirname(__DIR__, 2);
        if (!file_exists($repo . '/.git')) {
            self::markTestSkipped('needs a source checkout (.git), otherwise the real script would delete areas');
        }
        /** @var array<string, mixed> $all */
        $all = require $repo . '/generated/areas.php';
        $composer = new Composer();
        $package = new RootPackage('x/y', '1.0.0.0', '1.0.0');
        $package->setExtra([self::KEY => array_keys($all)]);
        $composer->setPackage($package);
        $composer->setConfig(new \Composer\Config(false, $repo));
        $composer->getConfig()->merge(['config' => ['vendor-dir' => $repo . '/vendor']]);
        $event = new Event('pre-autoload-dump', $composer, $this->io);

        Cleanup::removeUnusedAreas($event);

        self::assertStringContainsString('source', $this->io->getOutput());
        self::assertDirectoryExists($repo . '/generated/areas/Compute');
    }
}
