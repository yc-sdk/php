<?php

declare(strict_types=1);

namespace YcSdk\Codegen;

/** Probe classifier, per-service verdict and summary (endpoint-data design 6.3-6.5). Pure functions, no network. */
final class Probe
{
    private const CODES = [
        'OK', 'CANCELLED', 'UNKNOWN', 'INVALID_ARGUMENT', 'DEADLINE_EXCEEDED', 'NOT_FOUND', 'ALREADY_EXISTS',
        'PERMISSION_DENIED', 'RESOURCE_EXHAUSTED', 'FAILED_PRECONDITION', 'ABORTED', 'OUT_OF_RANGE', 'UNIMPLEMENTED',
        'INTERNAL', 'UNAVAILABLE', 'DATA_LOSS', 'UNAUTHENTICATED',
    ];

    public static function codeName(int $code): string
    {
        return self::CODES[$code] ?? "CODE $code";
    }

    /** @param bool $fromServer metadata of the response is not empty */
    public static function classify(int $code, bool $fromServer): ProbeOutcome
    {
        if ($code === 12) {
            return ProbeOutcome::Absent;
        }
        if (!$fromServer) {
            return ProbeOutcome::Retry;
        }
        if (in_array($code, [14, 4, 13, 2], true)) {
            return ProbeOutcome::Inconclusive;
        }

        return ProbeOutcome::Present;
    }

    /** $outcome is never Retry here: the caller turns an exhausted Retry into Network. */
    public static function decide(
        string $address,
        ProbeOutcome $outcome,
        int $code,
        string $details,
        bool $unreachable,
        ?string $before,
        bool $hasPrevious,
    ): Verdict {
        $name = self::codeName($code);
        if ($outcome === ProbeOutcome::Present) {
            return $unreachable
                ? new Verdict('warn', "$address → $name: answers, remove it from unreachable")
                : new Verdict('ok', '');
        }
        if ($outcome === ProbeOutcome::Inconclusive) {
            return new Verdict('warn', "$address → $name (inconclusive)");
        }
        if ($unreachable) {
            return new Verdict('ok', '');
        }

        $reason = $outcome === ProbeOutcome::Absent
            ? "$address → $name"
            : rtrim("$address: $name $details");
        $moved = !$hasPrevious || ($before !== null && $before !== $address);
        if (!$moved) {
            return new Verdict('warn', "$reason: missing, add a rule or list it in unreachable");
        }
        if ($before !== null) {
            $reason .= " (was $before)";
        }

        return new Verdict('fail', $reason);
    }

    /**
     * @param array<string, Verdict> $verdicts
     * @return string counts line, then FAIL lines, then WARN lines, each sorted by service name
     */
    public static function summary(array $verdicts): string
    {
        ksort($verdicts, SORT_STRING);
        $counts = ['ok' => 0, 'warn' => 0, 'fail' => 0];
        $fail = [];
        $warn = [];
        foreach ($verdicts as $service => $verdict) {
            $counts[$verdict->level]++;
            if ($verdict->level === 'fail') {
                $fail[] = "FAIL $service: $verdict->reason";
            } elseif ($verdict->level === 'warn') {
                $warn[] = "WARN $service: $verdict->reason";
            }
        }

        return implode("\n", [
            "{$counts['ok']} ok, {$counts['warn']} warn, {$counts['fail']} fail",
            ...$fail,
            ...$warn,
        ]);
    }
}
