<?php

declare(strict_types=1);

namespace YcSdk\Tests;

use Grpc\Channel;
use Grpc\ChannelCredentials;
use PHPUnit\Framework\TestCase;

final class PlatformTest extends TestCase
{
    public function testPhpIs64Bit(): void
    {
        self::assertSame(8, PHP_INT_SIZE);
    }

    public function testGrpcExtensionCreatesChannelWithoutNetwork(): void
    {
        $channel = new Channel('localhost:1', ['credentials' => ChannelCredentials::createInsecure()]);
        self::assertStringEndsWith('localhost:1', $channel->getTarget());
        $channel->close();
    }
}
