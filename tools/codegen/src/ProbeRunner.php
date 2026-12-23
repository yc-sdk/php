<?php

declare(strict_types=1);

namespace YcSdk\Codegen;

/** Spreads probe jobs over proc_open workers, results keep job order (endpoint-data design 6.1). */
final class ProbeRunner
{
    /** @param list<float> $delays */
    public function __construct(
        private readonly int $workers = 16,
        private readonly float $deadline = 15.0,
        private readonly array $delays = [1.0, 2.0, 4.0],
        private readonly ?string $rootCert = null,
        private readonly ?string $workerScript = null,
    ) {}

    /**
     * @param list<array{address: string, path: string}> $jobs
     * @return list<array{code: int, fromServer: bool, details: string}>
     */
    public function run(array $jobs, bool $retry = true): array
    {
        if ($jobs === []) {
            return [];
        }
        $script = $this->workerScript ?? dirname(__DIR__) . '/probe-worker.php';
        $count = min($this->workers, count($jobs));
        $slices = array_fill(0, $count, []);
        foreach ($jobs as $i => $job) {
            $slices[$i % $count][] = $job;
        }
        $files = [];
        $procs = [];
        try {
            foreach ($slices as $n => $slice) {
                $in = $this->tmp();
                $out = $this->tmp();
                $files[] = $in;
                $files[] = $out;
                file_put_contents($in, json_encode([
                    'deadline' => $this->deadline,
                    'delays' => $retry ? $this->delays : [],
                    'rootCert' => $this->rootCert,
                    'jobs' => $slice,
                ], JSON_THROW_ON_ERROR));
                $proc = proc_open(
                    [PHP_BINARY, $script, $in, $out],
                    [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => STDERR],
                    $pipes,
                    null,
                    ['ZEND_DONT_UNLOAD_MODULES' => '1'] + getenv(),
                );
                if (!\is_resource($proc)) {
                    throw new GeneratorException("probe worker $n failed: cannot start");
                }
                $procs[$n] = [$proc, $out];
            }
            $perWorker = [];
            foreach ($procs as $n => [$proc, $out]) {
                $exit = proc_close($proc);
                $decoded = $exit === 0 && is_file($out) ? json_decode((string) file_get_contents($out), true) : null;
                if ($exit !== 0 || !\is_array($decoded) || !array_is_list($decoded) || count($decoded) !== count($slices[$n])) {
                    throw new GeneratorException("probe worker $n failed: " . ($exit !== 0 ? "exit code $exit" : 'missing or invalid result'));
                }
                $perWorker[$n] = $decoded;
            }
        } finally {
            foreach ($procs as [$proc]) {
                // a failed sibling must not leave workers running; closed handles are skipped
                if (\is_resource($proc)) {
                    @proc_terminate($proc);
                    @proc_close($proc);
                }
            }
            foreach ($files as $f) {
                @unlink($f);
            }
        }
        $results = [];
        foreach (array_keys($jobs) as $i) {
            /** @var array{code: int, fromServer: bool, details: string} $r */
            $r = $perWorker[$i % $count][intdiv($i, $count)];
            $results[] = $r;
        }

        return $results;
    }

    private function tmp(): string
    {
        $f = tempnam(sys_get_temp_dir(), 'yc-probe-');
        if ($f === false) {
            throw new GeneratorException('cannot create a temp file');
        }

        return $f;
    }
}
