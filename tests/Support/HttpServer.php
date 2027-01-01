<?php

declare(strict_types=1);

namespace YcSdk\Tests\Support;

/** `php -S` on a free localhost port with a router script; requests are journaled by the router. */
final class HttpServer
{
    private bool $stopped = false;

    /** @param resource $process */
    private function __construct(private readonly int $port, private readonly string $dir, private $process) {}

    /** @param array<string, mixed> $config router config, see metadata-router.php */
    public static function start(string $router, array $config = []): self
    {
        $dir = sys_get_temp_dir() . '/yc-sdk-http-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        touch("$dir/requests.jsonl");
        file_put_contents("$dir/config.json", json_encode($config, JSON_THROW_ON_ERROR));
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        if ($probe === false) {
            throw new \RuntimeException('no free port');
        }
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $process = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:$port", $router],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', "$dir/stderr.log", 'w']],
            $pipes,
            null,
            array_merge(getenv(), ['ZEND_DONT_UNLOAD_MODULES' => '1', 'YC_HTTP_DIR' => $dir]),
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('cannot start http server');
        }
        $self = new self($port, $dir, $process);
        $deadline = microtime(true) + 10;
        while (($c = @stream_socket_client("tcp://127.0.0.1:$port", $e, $s, 0.2)) === false) {
            if (microtime(true) > $deadline) {
                $self->stop();
                throw new \RuntimeException('http server did not start: ' . (string) file_get_contents("$dir/stderr.log"));
            }
            usleep(50_000);
        }
        fclose($c);

        return $self;
    }

    /** @param array<string, mixed> $config replaces the router config of the running server */
    public function configure(array $config): void
    {
        file_put_contents("{$this->dir}/config.json", json_encode($config, JSON_THROW_ON_ERROR));
    }

    public function url(string $path): string
    {
        return "http://127.0.0.1:{$this->port}$path";
    }

    /** @return list<array{path: string, headers: array<string, string>}> */
    public function requests(): array
    {
        $out = [];
        foreach (file("{$this->dir}/requests.jsonl", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            /** @var array{path: string, headers: array<string, string>} $row */
            $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $out[] = $row;
        }

        return $out;
    }

    public function stop(): void
    {
        if ($this->stopped) {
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
        foreach (glob("{$this->dir}/*") ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->dir);
    }

    public function __destruct()
    {
        $this->stop();
    }
}
