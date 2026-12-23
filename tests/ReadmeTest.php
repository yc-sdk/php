<?php

declare(strict_types=1);

namespace YcSdk\Tests;

use PHPUnit\Framework\TestCase;

final class ReadmeTest extends TestCase
{
    public function testQuickstartIsInReadme(): void
    {
        $example = (string) file_get_contents(__DIR__ . '/../examples/quickstart.php');
        self::assertNotSame('', $example);
        self::assertStringContainsString($example, (string) file_get_contents(__DIR__ . '/../README.md'));
    }
}
