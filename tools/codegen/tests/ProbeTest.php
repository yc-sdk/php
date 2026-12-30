<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use YcSdk\Codegen\Probe;
use YcSdk\Codegen\ProbeOutcome;
use YcSdk\Codegen\Verdict;

#[CoversClass(Probe::class)]
#[CoversClass(ProbeOutcome::class)]
#[CoversClass(Verdict::class)]
final class ProbeTest extends TestCase
{
    private const ADDR = 'h.api.cloud.yandex.net:443';

    /** @return iterable<string, array{int, bool, ProbeOutcome}> */
    public static function classifyCases(): iterable
    {
        yield 'UNIMPLEMENTED without metadata' => [12, false, ProbeOutcome::Absent];
        yield 'UNIMPLEMENTED with metadata' => [12, true, ProbeOutcome::Absent];
        foreach ([14, 4, 13, 2, 16, 0] as $code) {
            yield "code $code without metadata" => [$code, false, ProbeOutcome::Retry];
        }
        foreach ([14, 4] as $code) {
            yield "code $code from server" => [$code, true, ProbeOutcome::Inconclusive];
        }
        foreach ([13, 2] as $code) {
            yield "code $code from server" => [$code, true, ProbeOutcome::Inconclusive];
        }
        foreach ([16, 7, 3, 5, 0] as $code) {
            yield "code $code from server" => [$code, true, ProbeOutcome::Present];
        }
    }

    #[DataProvider('classifyCases')]
    public function testClassify(int $code, bool $fromServer, ProbeOutcome $expected): void
    {
        self::assertSame($expected, Probe::classify($code, $fromServer));
    }

    public function testCodeName(): void
    {
        self::assertSame('OK', Probe::codeName(0));
        self::assertSame('UNIMPLEMENTED', Probe::codeName(12));
        self::assertSame('UNAUTHENTICATED', Probe::codeName(16));
        self::assertSame('CODE 17', Probe::codeName(17));
        self::assertSame('CODE -1', Probe::codeName(-1));
    }

    /** @return iterable<string, array{ProbeOutcome, int, bool, ?string, bool, string, string}> */
    public static function decideCases(): iterable
    {
        $addr = self::ADDR;
        // [outcome, code, unreachable, before, hasPrevious, level, reason]
        yield 'present, listed' => [ProbeOutcome::Present, 16, true, $addr, true, 'stale', "$addr → UNAUTHENTICATED: answers, remove it from unreachable"];
        yield 'present, not listed' => [ProbeOutcome::Present, 16, false, $addr, true, 'ok', ''];
        yield 'absent, listed' => [ProbeOutcome::Absent, 12, true, 'old:443', true, 'ok', ''];
        yield 'network, listed' => [ProbeOutcome::Network, 14, true, 'old:443', true, 'ok', ''];
        yield 'absent, moved' => [ProbeOutcome::Absent, 12, false, 'old:443', true, 'fail', "$addr → UNIMPLEMENTED (was old:443)"];
        yield 'absent, same address' => [ProbeOutcome::Absent, 12, false, $addr, true, 'missing', "$addr → UNIMPLEMENTED: add a rule or list it in unreachable"];
        yield 'absent, new service' => [ProbeOutcome::Absent, 12, false, null, true, 'missing', "$addr → UNIMPLEMENTED: add a rule or list it in unreachable"];
        yield 'absent, no previous data' => [ProbeOutcome::Absent, 12, false, null, false, 'fail', "$addr → UNIMPLEMENTED"];
        yield 'network, moved' => [ProbeOutcome::Network, 14, false, 'old:443', true, 'fail', "$addr: UNAVAILABLE connection refused (was old:443)"];
        yield 'network, same address' => [ProbeOutcome::Network, 14, false, $addr, true, 'warn', "$addr: UNAVAILABLE connection refused"];
        yield 'network, new service' => [ProbeOutcome::Network, 14, false, null, true, 'warn', "$addr: UNAVAILABLE connection refused"];
        yield 'network, no previous data' => [ProbeOutcome::Network, 14, false, null, false, 'fail', "$addr: UNAVAILABLE connection refused"];
        yield 'inconclusive, not listed' => [ProbeOutcome::Inconclusive, 13, false, $addr, true, 'warn', "$addr → INTERNAL (inconclusive)"];
        yield 'inconclusive, listed' => [ProbeOutcome::Inconclusive, 13, true, $addr, true, 'warn', "$addr → INTERNAL (inconclusive)"];
    }

    #[DataProvider('decideCases')]
    public function testDecide(
        ProbeOutcome $outcome,
        int $code,
        bool $unreachable,
        ?string $before,
        bool $hasPrevious,
        string $level,
        string $reason,
    ): void {
        $details = $outcome === ProbeOutcome::Network ? 'connection refused' : '';
        $verdict = Probe::decide(self::ADDR, $outcome, $code, $details, $unreachable, $before, $hasPrevious);

        self::assertSame($level, $verdict->level);
        self::assertSame($reason, $verdict->reason);
    }

    public function testNetworkWithoutDetailsHasNoTrailingSpace(): void
    {
        $verdict = Probe::decide(self::ADDR, ProbeOutcome::Network, 14, '', false, null, false);

        self::assertSame(self::ADDR . ': UNAVAILABLE', $verdict->reason);
    }

    public function testSummary(): void
    {
        $summary = Probe::summary([
            'b' => new Verdict('ok', ''),
            'c' => new Verdict('warn', 'C reason'),
            'a' => new Verdict('fail', 'A reason'),
            'd' => new Verdict('stale', 'D reason'),
            'e' => new Verdict('missing', 'E reason'),
        ]);

        self::assertSame("1 ok, 1 warn, 1 missing, 1 stale, 1 fail\nFAIL a: A reason\nMISSING e: E reason\nSTALE d: D reason\nWARN c: C reason", $summary);
    }

    public function testSummaryEmpty(): void
    {
        self::assertSame('0 ok, 0 warn, 0 missing, 0 stale, 0 fail', Probe::summary([]));
    }
}
