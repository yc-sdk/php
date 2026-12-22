<?php

declare(strict_types=1);

namespace YcSdk\Tests\Internal;

use Google\Protobuf\BoolValue;
use Google\Protobuf\Internal\DescriptorProto;
use Google\Protobuf\Duration;
use Google\Protobuf\Internal\FileDescriptorProto;
use Google\Protobuf\Internal\FileOptions;
use Google\Protobuf\ListValue;
use Google\Protobuf\Struct;
use Google\Protobuf\Timestamp;
use Google\Protobuf\Value;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use YcSdk\Exception\MissingRequiredFieldException;
use YcSdk\Exception\UsageException;
use YcSdk\Internal\ServiceStub;
use YcSdk\Sdk;

final class ServiceStubTest extends TestCase
{
    private const TABLE = [
        FileDescriptorProto::class => ['google.protobuf.FileDescriptorProto', [
            ['name', 'getName', true, false],
            ['message_type', 'getMessageType', false, true],
            ['options', 'getOptions', false, true],
        ]],
        DescriptorProto::class => ['google.protobuf.DescriptorProto', [['name', 'getName', true, false]]],
        FileOptions::class => ['google.protobuf.FileOptions', [['java_package', 'getJavaPackage', true, false]]],
        Struct::class => ['google.protobuf.Struct', [['fields', 'getFields', false, true]]],
        Value::class => ['google.protobuf.Value', [['string_value', 'getStringValue', true, false]]],
        Duration::class => ['google.protobuf.Duration', [['seconds', 'getSeconds', true, false]]],
        BoolValue::class => ['google.protobuf.BoolValue', [['value', 'getValue', true, false]]],
        ListValue::class => ['google.protobuf.ListValue', [['values', 'getValues', true, false]]],
    ];

    private ServiceStub $stub;

    protected function setUp(): void
    {
        $this->stub = new ServiceStub(new Sdk(new class implements \YcSdk\CredentialsProvider { // reaching the token path proves the call got past validation, with no network
            public function getToken(): string
            {
                throw new \YcSdk\Exception\CredentialsException('reached transport');
            }
        }, endpointOverrides: ['test' => 'localhost:1']), 'test.Service', self::TABLE);
    }

    private function assertMissing(callable $call, string $message, string $field): void
    {
        try {
            $call();
            self::fail('MissingRequiredFieldException expected');
        } catch (MissingRequiredFieldException $e) {
            self::assertSame($message, $e->messageName);
            self::assertSame($field, $e->fieldName);
            self::assertSame(sprintf('Missing required field "%s" in %s', $field, $message), $e->getMessage());
        }
    }

    public function testPaginateValidatesAtCall(): void
    {
        $this->assertMissing(
            function (): void {
                $this->stub->paginate('M', new FileDescriptorProto(), FileDescriptorProto::class, static fn($r) => [], null);
            },
            'google.protobuf.FileDescriptorProto',
            'name',
        );
    }

    public function testMissingTopLevelField(): void
    {
        $this->assertMissing(
            fn() => $this->stub->unary('Get', new FileDescriptorProto(), Duration::class, null),
            'google.protobuf.FileDescriptorProto',
            'name',
        );
    }

    public function testMissingInRepeatedElement(): void
    {
        $r = (new FileDescriptorProto())->setName('x')->setMessageType([new DescriptorProto()]);
        $this->assertMissing(
            fn() => $this->stub->unary('Get', $r, Duration::class, null),
            'google.protobuf.DescriptorProto',
            'name',
        );
    }

    public function testMissingInMapValue(): void
    {
        $r = (new Struct())->setFields(['k' => new Value()]);
        $this->assertMissing(
            fn() => $this->stub->unary('Get', $r, Duration::class, null),
            'google.protobuf.Value',
            'string_value',
        );
    }

    public function testMissingInPresentNestedMessage(): void
    {
        $r = (new FileDescriptorProto())->setName('x')->setOptions(new FileOptions());
        $this->assertMissing(
            fn() => $this->stub->unary('Get', $r, Duration::class, null),
            'google.protobuf.FileOptions',
            'java_package',
        );
    }

    /** @return iterable<string, array{\Google\Protobuf\Internal\Message, string, string}> */
    public static function defaults(): iterable
    {
        yield 'int 0' => [new Duration(), 'google.protobuf.Duration', 'seconds'];
        yield 'false' => [new BoolValue(), 'google.protobuf.BoolValue', 'value'];
        yield 'empty repeated' => [new ListValue(), 'google.protobuf.ListValue', 'values'];
    }

    #[DataProvider('defaults')]
    public function testDefaultsCountAsMissing(\Google\Protobuf\Internal\Message $request, string $message, string $field): void
    {
        $this->assertMissing(
            fn() => $this->stub->unary('Get', $request, Duration::class, null),
            $message,
            $field,
        );
    }

    public function testValidRequestReachesStub(): void
    {
        $this->expectException(\YcSdk\Exception\CredentialsException::class);
        $this->stub->unary('Get', (new FileDescriptorProto())->setName('x'), Duration::class, null);
    }

    public function testUnknownClassReachesStub(): void
    {
        $this->expectException(\YcSdk\Exception\CredentialsException::class);
        $this->stub->unary('Get', new Timestamp(), Duration::class, null);
    }

    public function testEveryRequestTakingCallValidatesAtCallTime(): void
    {
        $bad = new FileDescriptorProto();
        $calls = [
            fn() => $this->stub->operation('Op', $bad, null, null, null),
            function () use ($bad): void {
                $this->stub->serverStreaming('S', $bad, Duration::class, null);
            },
            function () use ($bad): void {
                $this->stub->paginate('List', $bad, ListValue::class, static fn(ListValue $r) => $r->getValues(), null);
            },
            fn() => $this->stub->resolveId('List', $bad, 'x', ListValue::class, static fn(ListValue $r) => [], null),
        ];
        foreach ($calls as $call) {
            $this->assertMissing($call, 'google.protobuf.FileDescriptorProto', 'name');
        }
    }

    public function testStreamsOfRequestsAreNotValidated(): void
    {
        try {
            $this->stub->clientStreaming('Up', [new FileDescriptorProto()], Duration::class, null);
            self::fail('CredentialsException expected');
        } catch (\YcSdk\Exception\CredentialsException) { // got past validation to the transport
        }
        $this->expectException(\YcSdk\Exception\CredentialsException::class);
        $this->stub->bidiStreaming('Bi', FileDescriptorProto::class, Duration::class, null);
    }

    public function testResolveIdRequiresName(): void
    {
        $this->assertMissing(
            fn() => $this->stub->resolveId('List', new Timestamp(), '', Duration::class, static fn(Duration $d) => [], null),
            'google.protobuf.Timestamp',
            'name',
        );
    }

    public function testOneofAllowsAtMostOne(): void
    {
        $this->stub->oneof('x.Req.source', ['a' => null, 'b' => 1]);
        $this->expectException(UsageException::class);
        $this->expectExceptionMessage('Only one field of oneof x.Req.source may be set, got: a, b');
        $this->stub->oneof('x.Req.source', ['a' => 0, 'b' => '']);
    }
}
