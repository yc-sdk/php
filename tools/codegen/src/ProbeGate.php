<?php

declare(strict_types=1);

namespace YcSdk\Codegen;

/** Network probe gate: one verdict per service, candidate hints for failures (endpoint-data design 6.2-6.5). */
final class ProbeGate
{
    /**
     * @param array<string, array{probe: string, methods: list<string>}> $services
     * @param array{prefixes: array<string, string>, unreachable: array<string, string>} $overrides
     * @param array{map: array<string, string>, snapshot: array<string, string>} $harvested
     * @param ?array{map: array<string, string>, snapshot: array<string, string>} $previous
     * @return array<string, Verdict>
     */
    public static function run(array $services, array $overrides, array $harvested, ?array $previous, ProbeRunner $runner): array
    {
        $verdicts = [];
        $absent = []; // services that need candidate hints
        $jobs = [];
        $jobService = [];
        foreach ($services as $service => $info) {
            $service = (string) $service;
            $r = EndpointMap::resolve($service, $overrides, $harvested);
            $before = $previous === null ? null : EndpointMap::resolve($service, $overrides, $previous)->address;
            if ($r->address === null) {
                if (!EndpointMap::isUnreachable($service, $overrides)) {
                    $verdicts[$service] = new Verdict('fail', ($r->error ?? 'no rule') . ($before !== null ? " (was $before)" : ''));
                    $absent[] = $service;
                } else {
                    $verdicts[$service] = new Verdict('ok', '');
                }
                continue;
            }
            $jobs[] = ['address' => $r->address, 'path' => "/$service/{$info['probe']}"];
            $jobService[] = $service;
        }

        foreach ($runner->run($jobs) as $i => $res) {
            $service = $jobService[$i];
            $address = $jobs[$i]['address'];
            $outcome = Probe::classify($res['code'], $res['fromServer']);
            if ($outcome === ProbeOutcome::Retry) {
                $outcome = ProbeOutcome::Network;
            }
            $before = $previous === null ? null : EndpointMap::resolve($service, $overrides, $previous)->address;
            $verdict = Probe::decide(
                $address,
                $outcome,
                $res['code'],
                $res['details'],
                EndpointMap::isUnreachable($service, $overrides),
                $before,
                $previous !== null,
            );
            $verdicts[$service] = $verdict;
            if ($outcome === ProbeOutcome::Absent && $verdict->level !== 'ok') {
                $absent[] = $service;
            }
        }

        if ($absent !== []) {
            self::addCandidates($verdicts, $absent, $services, $overrides, $harvested, $runner);
        }
        ksort($verdicts, SORT_STRING);

        return $verdicts;
    }

    /**
     * @param array<string, Verdict> $verdicts
     * @param list<string> $absent
     * @param array<string, array{probe: string, methods: list<string>}> $services
     * @param array{prefixes: array<string, string>, unreachable: array<string, string>} $overrides
     * @param array{map: array<string, string>, snapshot: array<string, string>} $harvested
     */
    private static function addCandidates(array &$verdicts, array $absent, array $services, array $overrides, array $harvested, ProbeRunner $runner): void
    {
        $ids = [];
        foreach ($harvested['snapshot'] as $id => $address) {
            $ids[$address][] = (string) $id;
        }
        foreach ($overrides['prefixes'] as $value) {
            if (EndpointData::isAddress($value)) {
                $ids[$value] ??= [];
            }
        }
        ksort($ids, SORT_STRING);
        $jobs = [];
        $meta = [];
        foreach ($absent as $service) {
            foreach ($ids as $address => $list) {
                $jobs[] = ['address' => (string) $address, 'path' => "/$service/{$services[$service]['probe']}"];
                $meta[] = [$service, (string) $address, $list];
            }
        }
        $lines = [];
        foreach ($runner->run($jobs, false) as $i => $res) {
            if (Probe::classify($res['code'], $res['fromServer']) !== ProbeOutcome::Present) {
                continue;
            }
            [$service, $address, $list] = $meta[$i];
            sort($list, SORT_STRING);
            $lines[$service][] = "$address (" . Probe::codeName($res['code']) . ')' . ($list === [] ? '' : ' → id ' . implode(', ', $list));
        }
        foreach ($absent as $service) {
            if (!isset($lines[$service])) {
                continue;
            }
            $v = $verdicts[$service];
            $verdicts[$service] = new Verdict($v->level, $v->reason . "\n     candidates: " . implode(', ', $lines[$service]));
        }
    }
}
