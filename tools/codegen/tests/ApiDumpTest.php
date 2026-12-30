<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use YcSdk\Codegen\ApiDiff;
use YcSdk\Codegen\ApiDump;

/** @phpstan-import-type Dump from ApiDiff */
#[CoversClass(ApiDump::class)]
final class ApiDumpTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/ycapi' . bin2hex(random_bytes(6));
        mkdir($this->tmp);
    }

    protected function tearDown(): void
    {
        Fixture::rmrf($this->tmp);
    }

    public function testDocType(): void
    {
        $doc = <<<'DOC'
            /**
             * Creates a thing, see {@see self::get()}.
             *
             * @param array<string, list<A|B>>|null $labels Resource labels.
             * @param array{
             *     a: int,
             * } &...$shape
             * @param $untyped
             * @param list<string $broken
             * @return \Generator<int, \A, mixed, void>
             */
            DOC;
        self::assertSame('array<string, list<A|B>>|null', ApiDump::docType($doc, '@param', 'labels'));
        self::assertSame('array{ a: int, }', ApiDump::docType($doc, '@param', 'shape'));
        self::assertSame('\Generator<int, \A, mixed, void>', ApiDump::docType($doc, '@return'));
        self::assertNull(ApiDump::docType($doc, '@param', 'other'));
        self::assertNull(ApiDump::docType($doc, '@param', 'untyped'));
        self::assertNull(ApiDump::docType($doc, '@param', 'broken'));
        self::assertNull(ApiDump::docType($doc, '@var'));
        self::assertSame('$this', ApiDump::docType('/** @return $this */', '@return'));
    }

    #[TestWith(['@return callable(): string', 'callable():string'])]
    #[TestWith(['@return list<string> | null The names.', 'list<string>|null'])]
    #[TestWith(['@return A & B', 'A&B'])]
    #[TestWith(['@return callable() : A|B the result', 'callable():A|B'])]
    #[TestWith(['@return list<string> Names | ids.', 'list<string>'])]
    #[TestWith(['@param \Closure(int): ApiException $x', '\Closure(int):ApiException'])]
    #[TestWith(['@param string &$x', 'string'])]
    #[TestWith(['@param string ...$x', 'string'])]
    #[TestWith(['@param A | B &...$x Both.', 'A|B'])]
    public function testDocTypeWithSpaces(string $line, string $type): void
    {
        $tag = str_starts_with($line, '@param') ? '@param' : '@return';

        self::assertSame($type, ApiDump::docType("/** {$line} */", $tag, $tag === '@param' ? 'x' : null));
    }

    public function testRootsAreThoseOfComposer(): void
    {
        /** @var array{autoload: array{'psr-4': array<string, list<string>>}} $composer */
        $composer = json_decode((string) file_get_contents(self::ROOT . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(
            array_map(static fn(string $root): string => rtrim($root, '/'), $composer['autoload']['psr-4']['YcSdk\\']),
            ApiDump::ROOTS,
        );
    }

    public function testField(): void
    {
        $line = static fn(string $field): string => "/**\n * Generated from protobuf field <code>{$field}</code>\n */";

        self::assertSame('map<string, .a.B> items', ApiDump::field($line('optional map<string, .a.B> items = 3 [json_name = "items"];')));
        self::assertSame('repeated string x', ApiDump::field($line('repeated string x = 2;')));
        self::assertNull(ApiDump::field('/** @return string */'));
    }

    public function testPackage(): void
    {
        $dump = $this->dump(__DIR__ . '/../fixtures/api');
        $ns = 'YcSdk\ApiSample\\';

        self::assertSame(
            [$ns . 'Client', $ns . 'Color', $ns . 'Contract', $ns . 'Failure', $ns . 'Message', $ns . 'Mode'],
            array_keys($dump),
        );

        $client = $dump[$ns . 'Client'];
        self::assertSame(['create'], array_keys($client['methods']));
        self::assertSame(['LIMIT' => '10'], $client['constants']);
        self::assertSame(['region' => ['type' => 'string', 'readonly' => false, 'static' => false]], $client['properties']);
        self::assertSame([
            'static' => false,
            'params' => [
                'names' => ['type' => '?array', 'doc' => 'list<string>|null', 'optional' => true, 'variadic' => false, 'byRef' => false],
                'rest' => ['type' => 'string', 'doc' => null, 'optional' => true, 'variadic' => true, 'byRef' => true],
            ],
            'return' => 'object',
            'doc' => '\YcSdk\OperationHandle<\YcSdk\ApiSample\Message, \YcSdk\ApiSample\Message>',
            'field' => null,
        ], $client['methods']['create']);

        $message = $dump[$ns . 'Message'];
        self::assertTrue($message['final']);
        self::assertNull($message['methods']['getItems']['return']);
        self::assertSame('array<string, object>', $message['methods']['getItems']['doc']);
        self::assertSame('map<string, .a.B> items', $message['methods']['getItems']['field']);
        self::assertNull($message['methods']['setItems']['field']);

        self::assertSame('interface', $dump[$ns . 'Contract']['kind']);
        self::assertSame('?string', $dump[$ns . 'Contract']['methods']['run']['return']);

        self::assertSame('enum', $dump[$ns . 'Color']['kind']);
        self::assertSame(['Green' => '"green"', 'Red' => '"red"'], $dump[$ns . 'Color']['constants']);

        self::assertSame(['A' => '"case"', 'B' => '"case"', 'DEF' => '"B"'], $dump[$ns . 'Mode']['constants']);

        self::assertContains('RuntimeException', $dump[$ns . 'Failure']['parents']);
        self::assertSame([], $dump[$ns . 'Failure']['methods']);
        self::assertSame([], $dump[$ns . 'Failure']['properties']);
    }

    public function testOwnPackageDiffIsEmpty(): void
    {
        $dump = $this->dump(self::ROOT);
        $first = file_get_contents($this->tmp . '/out.json');
        self::assertSame([], ApiDiff::breaks($dump, $this->dump(self::ROOT)));
        self::assertSame($first, file_get_contents($this->tmp . '/out.json'));

        self::assertArrayHasKey('YcSdk\Sdk', $dump);
        self::assertSame([], preg_grep('/^YcSdk\\\\(Internal|Codegen)\\\\|\\\\GPBMetadata\\\\/', array_keys($dump)));
        // vendor/ lies inside the repository, but it is not the package
        self::assertArrayNotHasKey('getMessage', $dump['YcSdk\Exception\ApiException']['methods']);
        self::assertArrayNotHasKey('mergeFromString', $dump['YcSdk\Operation\Operation']['methods']);
    }

    public function testForeignFileFails(): void
    {
        $this->write('src/ApiSample/Child.php', 'class Child extends \YcSdk\Exception\YcException {}');

        $stderr = $this->fails($this->tmp);
        self::assertStringContainsString('YcSdk\Exception\YcException', $stderr);
        self::assertStringContainsString('src/Exception/YcException.php', $stderr);
    }

    public function testFatalErrorFails(): void
    {
        $this->write('src/ApiSample/Broken.php', 'class Broken implements \Countable {}');

        self::assertStringContainsString('Broken', $this->fails($this->tmp));
    }

    public function testEmptyPackageFails(): void
    {
        self::assertStringContainsString('src', $this->fails($this->tmp));

        mkdir($this->tmp . '/src');
        self::assertStringContainsString('no classes', $this->fails($this->tmp));
    }

    public function testBadArguments(): void
    {
        [$code, $stderr] = $this->cli([$this->tmp]);
        self::assertSame(2, $code);
        self::assertStringContainsString('usage', $stderr);
    }

    private function write(string $file, string $declaration): void
    {
        $path = $this->tmp . '/' . $file;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o777, true);
        }
        file_put_contents($path, "<?php\n\ndeclare(strict_types=1);\n\nnamespace YcSdk\\ApiSample;\n\n{$declaration}\n");
    }

    /** @return Dump */
    private function dump(string $dir): array
    {
        [$code, $stderr] = $this->cli([$dir, $this->tmp . '/out.json']);
        self::assertSame(0, $code, $stderr);

        /** @var Dump */
        return json_decode((string) file_get_contents($this->tmp . '/out.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function fails(string $dir): string
    {
        file_put_contents($this->tmp . '/out.json', 'stale');
        [$code, $stderr] = $this->cli([$dir, $this->tmp . '/out.json']);
        self::assertSame(1, $code, $stderr);
        self::assertFileDoesNotExist($this->tmp . '/out.json');

        return $stderr;
    }

    /**
     * @param list<string> $args
     * @return array{int, string} exit code and stderr
     */
    private function cli(array $args): array
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/../api-dump.php', ...$args],
            [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $stderr = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $stderr];
    }
}
