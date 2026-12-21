<?php

declare(strict_types=1);

namespace YcSdk\Tests\Support;

/**
 * Fake gRPC server over ext-grpc in a child process (design 9.1). A new server per test: the retry
 * budget lives in the persistent channel keyed by address + args.
 */
final class FakeServer
{
    private static ?string $dir = null;
    private static string $cert = '';
    private static int $counter = 0;

    private bool $stopped = false;

    /** @param resource|null $process */
    private function __construct(
        private readonly string $port,
        private readonly string $journalPath,
        private $process,
    ) {}

    /** Starts `php tests/Support/fake-server.php <scenario> <journal> <key> <cert>`; waits for the port on stdout. */
    public static function start(string $scenario): self
    {
        $dir = self::dir();
        $n = ++self::$counter;
        $journal = "$dir/journal-$n.jsonl";
        $stderr = "$dir/stderr-$n.log";
        touch($journal);
        $env = array_merge(getenv(), ['ZEND_DONT_UNLOAD_MODULES' => '1']);
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fake-server.php', $scenario, $journal, "$dir/key.pem", "$dir/cert.pem"],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $stderr, 'w']],
            $pipes,
            null,
            $env,
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('cannot start fake server');
        }
        $line = '';
        $deadline = microtime(true) + 10;
        while (!str_contains($line, "\n") && microtime(true) < $deadline) {
            $r = [$pipes[1]];
            $w = $e = null;
            if (stream_select($r, $w, $e, 0, 100_000) > 0) {
                $chunk = fread($pipes[1], 64);
                if ($chunk === '' || $chunk === false) {
                    break;
                }
                $line .= $chunk;
            }
        }
        fclose($pipes[1]);
        $port = trim($line);
        if (!ctype_digit($port) || $port === '0') {
            $self = new self('0', $journal, $process);
            $self->stop();
            throw new \RuntimeException('fake server did not report a port; stderr: ' . (string) file_get_contents($stderr));
        }

        return new self($port, $journal, $process);
    }

    public function address(): string
    {
        return "localhost:{$this->port}";
    }

    /** PEM of the self-signed certificate for localhost (SAN DNS:localhost); one per test run. */
    public static function rootCert(): string
    {
        self::dir();

        return self::$cert;
    }

    /**
     * Journal in arrival order. An entry is written before the status is sent, so it is visible as soon
     * as the client call returns; `cancelled` is merged from a marker written after the status batch and
     * may lag: tests asserting `cancelled` must poll.
     *
     * @return list<array{method: string, metadata: array<string, list<string>>, messages: list<string>, cancelled: bool}>
     */
    public function calls(): array
    {
        $entries = [];
        foreach (file($this->journalPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            /** @var array<string, mixed> $row */
            $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $id = is_int($row['id']) ? $row['id'] : 0;
            if (isset($entries[$id]) && !isset($row['method'])) {
                $entries[$id]['cancelled'] = (bool) $row['cancelled'];
                continue;
            }
            /** @var array{method: string, metadata: array<string, list<string>>, messages: list<string>, cancelled: bool} $entry */
            $entry = $row;
            $entry['messages'] = array_map(static fn(string $m): string => (string) base64_decode($m, true), $entry['messages']);
            $entries[$id] = $entry;
        }
        ksort($entries);

        return array_values($entries);
    }

    public function stop(): void
    {
        if ($this->stopped || $this->process === null) {
            return;
        }
        $this->stopped = true;
        proc_terminate($this->process, 15);
        $deadline = microtime(true) + 3;
        while (proc_get_status($this->process)['running'] && microtime(true) < $deadline) {
            usleep(10_000);
        }
        if (proc_get_status($this->process)['running']) {
            proc_terminate($this->process, 9);
        }
        proc_close($this->process);
        $this->process = null;
    }

    public function __destruct()
    {
        $this->stop();
    }

    private static function dir(): string
    {
        if (self::$dir !== null) {
            return self::$dir;
        }
        $dir = sys_get_temp_dir() . '/yc-sdk-fake-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        register_shutdown_function(static function () use ($dir): void {
            foreach (glob("$dir/*") ?: [] as $f) {
                unlink($f);
            }
            rmdir($dir);
        });
        $conf = "$dir/openssl.cnf";
        file_put_contents($conf, "[req]\ndistinguished_name=dn\nprompt=no\nx509_extensions=v3\n[dn]\nCN=localhost\n[v3]\nsubjectAltName=DNS:localhost\n");
        $opts = ['config' => $conf, 'digest_alg' => 'sha256', 'x509_extensions' => 'v3'];
        $key = openssl_pkey_new(['config' => $conf, 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($key === false) {
            throw new \RuntimeException('openssl_pkey_new failed');
        }
        $csrKey = $key; // openssl_csr_new takes the key by reference
        $csr = openssl_csr_new(['commonName' => 'localhost'], $csrKey, $opts);
        $x509 = $csr instanceof \OpenSSLCertificateSigningRequest ? openssl_csr_sign($csr, null, $key, 1, $opts) : false;
        $cert = '';
        $keyPem = '';
        if ($x509 === false) {
            throw new \RuntimeException('cannot generate test certificate: ' . openssl_error_string());
        }
        openssl_x509_export($x509, $cert);
        openssl_pkey_export($key, $keyPem, null, ['config' => $conf]);
        file_put_contents("$dir/key.pem", $keyPem);
        file_put_contents("$dir/cert.pem", $cert);
        self::$cert = is_string($cert) ? $cert : '';

        return self::$dir = $dir;
    }
}
