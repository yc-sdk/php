<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use YcSdk\Codegen\GeneratorException;
use YcSdk\Codegen\ProbeGate;
use YcSdk\Codegen\ProbeRunner;
use YcSdk\Codegen\ProbeWorker;
use YcSdk\Tests\Support\FakeServer;

#[CoversClass(ProbeGate::class)]
#[CoversClass(ProbeRunner::class)]
#[CoversClass(ProbeWorker::class)]
final class ProbeGateTest extends TestCase
{
    private const NONE = ['prefixes' => [], 'unreachable' => []];

    private FakeServer $a;
    private FakeServer $b;

    protected function setUp(): void
    {
        $this->a = FakeServer::start('probe-a');
        $this->b = FakeServer::start('probe-b');
    }

    protected function tearDown(): void
    {
        $this->a->stop();
        $this->b->stop();
    }

    private function runner(): ProbeRunner
    {
        return new ProbeRunner(2, 5.0, [0.0, 0.0, 0.0], FakeServer::rootCert());
    }

    /** @return array{map: array<string, string>, snapshot: array<string, string>, missing: array<string, string>} */
    private function harvested(string $moved = 'a'): array
    {
        $map = [];
        foreach (['Present', 'Internal', 'Busy', 'Gone'] as $s) {
            $map["test.v1.$s"] = 'a';
        }
        $map['test.v1.Moved'] = $moved;
        $map['test.v1.Closed'] = 'closed';

        return [
            'map' => $map,
            'snapshot' => ['a' => $this->a->address(), 'b1' => $this->b->address(), 'b2' => $this->b->address(), 'closed' => 'localhost:1'],
            'missing' => [],
        ];
    }

    /**
     * @param list<string> $names
     * @return array<string, array{probe: string, methods: list<string>}>
     */
    private static function services(array $names): array
    {
        $out = [];
        foreach ($names as $n) {
            $out["test.v1.$n"] = ['probe' => 'Get', 'methods' => ["test.v1.$n.Get"]];
        }

        return $out;
    }

    public function testVerdicts(): void
    {
        $b = $this->b->address();
        $v = ProbeGate::run(
            self::services(['Present', 'Internal', 'Busy', 'Moved', 'Gone']),
            self::NONE,
            $this->harvested(),
            $this->harvested('b1'),
            $this->runner(),
        );
        self::assertSame('ok', $v['test.v1.Present']->level);
        foreach (['Internal', 'Busy'] as $s) {
            self::assertSame('warn', $v["test.v1.$s"]->level);
            self::assertStringContainsString('(inconclusive)', $v["test.v1.$s"]->reason);
        }
        self::assertSame('fail', $v['test.v1.Moved']->level);
        self::assertStringContainsString("(was $b)", $v['test.v1.Moved']->reason);
        self::assertStringContainsString("$b (UNAUTHENTICATED) → id b1, b2", $v['test.v1.Moved']->reason);
        $line = strstr($v['test.v1.Moved']->reason, 'candidates:');
        self::assertIsString($line);
        self::assertStringNotContainsString($this->a->address(), $line);
        self::assertStringNotContainsString('localhost:1 ', $line);
        self::assertSame('missing', $v['test.v1.Gone']->level);
    }

    public function testUnreachable(): void
    {
        $o = ['prefixes' => [], 'unreachable' => ['test.v1.Gone' => 'x', 'test.v1.Present' => 'x']];
        $v = ProbeGate::run(self::services(['Present', 'Gone']), $o, $this->harvested(), null, $this->runner());
        self::assertSame('ok', $v['test.v1.Gone']->level);
        self::assertSame('stale', $v['test.v1.Present']->level);
        self::assertStringContainsString('remove it from unreachable', $v['test.v1.Present']->reason);
    }

    public function testClosedPortIsNetwork(): void
    {
        $v = ProbeGate::run(self::services(['Closed']), self::NONE, $this->harvested(), null, $this->runner());
        self::assertSame('fail', $v['test.v1.Closed']->level);
        self::assertStringStartsWith('localhost:1: UNAVAILABLE', $v['test.v1.Closed']->reason);
        self::assertStringNotContainsString('candidates:', $v['test.v1.Closed']->reason);

        $o = ['prefixes' => [], 'unreachable' => ['test.v1.Closed' => 'x']];
        $v = ProbeGate::run(self::services(['Closed']), $o, $this->harvested(), null, $this->runner());
        self::assertSame('ok', $v['test.v1.Closed']->level);
    }

    public function testUnresolvableFailsWithCandidates(): void
    {
        $h = $this->harvested();
        unset($h['map']['test.v1.Moved']);
        $v = ProbeGate::run(self::services(['Moved']), self::NONE, $h, null, $this->runner());
        self::assertSame('fail', $v['test.v1.Moved']->level);
        self::assertStringContainsString('no rule', $v['test.v1.Moved']->reason);
        self::assertStringContainsString($this->b->address() . ' (UNAUTHENTICATED)', $v['test.v1.Moved']->reason);
    }

    public function testNewServiceWithoutRuleIsMissing(): void
    {
        $h = $this->harvested();
        unset($h['map']['test.v1.Moved']);
        $v = ProbeGate::run(self::services(['Moved']), self::NONE, $h, $h, $this->runner());
        self::assertSame('missing', $v['test.v1.Moved']->level);
        self::assertStringContainsString('no rule', $v['test.v1.Moved']->reason);
        self::assertStringContainsString($this->b->address() . ' (UNAUTHENTICATED)', $v['test.v1.Moved']->reason);
    }

    public function testLostRuleFails(): void
    {
        $previous = $this->harvested('b1');
        $h = $this->harvested();
        unset($h['map']['test.v1.Moved']);
        $v = ProbeGate::run(self::services(['Moved']), self::NONE, $h, $previous, $this->runner());
        self::assertSame('fail', $v['test.v1.Moved']->level);
        self::assertStringContainsString('(was ' . $this->b->address() . ')', $v['test.v1.Moved']->reason);
    }

    public function testUnreachableAnsweringElsewhereIsStale(): void
    {
        $h = $this->harvested();
        unset($h['map']['test.v1.Moved']);
        $o = ['prefixes' => [], 'unreachable' => ['test.v1.Moved' => 'x']];
        $v = ProbeGate::run(self::services(['Moved']), $o, $h, $h, $this->runner());
        self::assertSame('stale', $v['test.v1.Moved']->level);
        self::assertStringStartsWith('listed in unreachable, answers elsewhere', $v['test.v1.Moved']->reason);
        self::assertStringContainsString('candidates: ' . $this->b->address(), $v['test.v1.Moved']->reason);
    }

    public function testUnreachableSilentEverywhereIsOk(): void
    {
        $o = ['prefixes' => [], 'unreachable' => ['test.v1.Nope' => 'x']];
        $v = ProbeGate::run(self::services(['Nope']), $o, $this->harvested(), null, $this->runner());
        self::assertSame('ok', $v['test.v1.Nope']->level);
        self::assertSame('', $v['test.v1.Nope']->reason);
    }

    public function testOverrideAddressIsOfferedAsCandidate(): void
    {
        $c = FakeServer::start('probe-b');
        try {
            $h = $this->harvested();
            unset($h['map']['test.v1.Moved']);
            $o = ['prefixes' => ['test.v1.Static' => $c->address()], 'unreachable' => []];
            $v = ProbeGate::run(self::services(['Moved']), $o, $h, null, $this->runner());
            self::assertSame('fail', $v['test.v1.Moved']->level);
            $reason = $v['test.v1.Moved']->reason;
            self::assertStringContainsString($c->address() . ' (UNAUTHENTICATED)', $reason);
            self::assertStringNotContainsString($c->address() . ' (UNAUTHENTICATED) →', $reason);
        } finally {
            $c->stop();
        }
    }

    public function testFailedWorkerDoesNotLeaveOthersRunning(): void
    {
        $before = glob(sys_get_temp_dir() . '/yc-probe-*') ?: [];
        $script = sys_get_temp_dir() . '/yc-probe-die-' . getmypid() . '.php';
        file_put_contents($script, "<?php\n\$j = json_decode(file_get_contents(\$argv[1]), true);\nif (\$j['jobs'][0]['path'] === '/x/Die') { exit(3); }\nsleep(5);\n");
        $start = microtime(true);
        try {
            (new ProbeRunner(2, 5.0, [], null, $script))->run([
                ['address' => 'localhost:1', 'path' => '/x/Die'],
                ['address' => 'localhost:1', 'path' => '/x/Sleep'],
            ]);
            self::fail('expected GeneratorException');
        } catch (GeneratorException $e) {
            self::assertStringContainsString('probe worker 0 failed', $e->getMessage());
        }
        self::assertLessThan(3.0, microtime(true) - $start);
        // argv form, no shell: a `sh -c` wrapper would carry $script in its own command line and match
        $pids = self::capture(['pgrep', '-f', $script]);
        self::assertSame('', $pids, 'sibling worker still running: ' . ($pids === '' ? '' : self::capture(['ps', '-o', 'pid,ppid,stat,args', '-p', str_replace("\n", ',', $pids)])));
        unlink($script);
        self::assertSame($before, glob(sys_get_temp_dir() . '/yc-probe-*') ?: []);
    }

    public function testRunnerKeepsJobOrder(): void
    {
        $a = $this->a->address();
        $b = $this->b->address();
        $r = $this->runner()->run([
            ['address' => $a, 'path' => '/test.v1.Present/Get'],
            ['address' => $b, 'path' => '/test.v1.Present/Get'],
            ['address' => $b, 'path' => '/test.v1.Moved/Get'],
            ['address' => $a, 'path' => '/test.v1.Nope/Get'],
            ['address' => $a, 'path' => '/test.v1.Present/Get'],
        ], false);
        self::assertSame([16, 12, 16, 12, 16], array_column($r, 'code'));
        self::assertSame([], $this->runner()->run([]));
    }

    public function testWorkerFailureIsReported(): void
    {
        $script = sys_get_temp_dir() . '/yc-probe-die-' . getmypid() . '.php';
        file_put_contents($script, "<?php\nexit(3);\n");
        try {
            $this->expectException(GeneratorException::class);
            $this->expectExceptionMessage('probe worker 0 failed');
            (new ProbeRunner(1, 5.0, [], null, $script))->run([['address' => 'localhost:1', 'path' => '/x/Y']]);
        } finally {
            unlink($script);
        }
    }

    /** @param list<string> $argv */
    private static function capture(array $argv): string
    {
        $proc = proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($proc);

        return trim($out);
    }
}
