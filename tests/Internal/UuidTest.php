<?php

declare(strict_types=1);

namespace YcSdk\Tests\Internal;

use PHPUnit\Framework\TestCase;
use YcSdk\Internal\Uuid;

final class UuidTest extends TestCase
{
    public function testV4Format(): void
    {
        $seen = [];
        for ($i = 0; $i < 1000; $i++) {
            $uuid = Uuid::v4();
            self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $uuid);
            $seen[$uuid] = true;
        }
        self::assertCount(1000, $seen);
    }
}
