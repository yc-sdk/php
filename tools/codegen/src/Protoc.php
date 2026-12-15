<?php

declare(strict_types=1);

namespace YcSdk\Codegen;

use Google\Protobuf\Internal\FileDescriptorSet;

final class Protoc
{
    private function __construct(private readonly string $dir) {}

    public static function ensure(string $pinFile, string $cacheDir): self
    {
        $pin = json_decode((string) file_get_contents($pinFile), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($pin) || !is_string($pin['version'] ?? null) || !is_array($pin['sha256'] ?? null)) {
            throw new GeneratorException("Bad protoc pin file $pinFile");
        }
        $v = $pin['version'];
        $platform = self::platform(PHP_OS_FAMILY, php_uname('m'));
        $sha = $pin['sha256'][$platform] ?? null;
        if (!is_string($sha)) {
            throw new GeneratorException("No protoc checksum pinned for $platform");
        }
        $dir = "$cacheDir/protoc-$v-$platform";
        $self = new self($dir);
        if (is_file($self->binary())) {
            return $self;
        }

        if (!is_dir($cacheDir) && !mkdir($cacheDir, 0777, true) && !is_dir($cacheDir)) {
            throw new GeneratorException("Cannot create $cacheDir");
        }
        $zip = "$cacheDir/protoc-$v-$platform.zip";
        $url = "https://github.com/protocolbuffers/protobuf/releases/download/v$v/protoc-$v-$platform.zip";
        if (!@copy($url, $zip)) {
            throw new GeneratorException("Cannot download $url");
        }
        try {
            self::verify($zip, $sha);
            self::exec(['unzip', '-q', '-o', $zip, '-d', $dir]);
        } finally {
            @unlink($zip);
        }
        chmod($self->binary(), 0755);

        return $self;
    }

    public static function platform(string $osFamily, string $machine): string
    {
        $arm = in_array($machine, ['arm64', 'aarch64'], true);
        if ($machine !== 'x86_64' && !$arm) {
            throw new GeneratorException("Unsupported machine $machine");
        }

        return match ($osFamily) {
            'Darwin' => $arm ? 'osx-aarch_64' : 'osx-x86_64',
            'Linux' => $arm ? 'linux-aarch_64' : 'linux-x86_64',
            default => throw new GeneratorException("Unsupported OS $osFamily"),
        };
    }

    public static function verify(string $file, string $sha256): void
    {
        $actual = hash_file('sha256', $file);
        if ($actual !== $sha256) {
            throw new GeneratorException(sprintf('Checksum mismatch for %s: expected %s, got %s', $file, $sha256, (string) $actual));
        }
    }

    /** @return list<string> */
    public static function targets(string $protoRoot): array
    {
        $root = rtrim($protoRoot, '/');
        $out = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f instanceof \SplFileInfo && $f->isFile() && str_ends_with($f->getFilename(), '.proto')) {
                $out[] = substr($f->getPathname(), strlen($root) + 1);
            }
        }
        sort($out);

        return $out;
    }

    public function binary(): string
    {
        return $this->dir . '/bin/protoc';
    }

    public function includeDir(): string
    {
        return $this->dir . '/include';
    }

    /** @param list<string> $args */
    public function run(array $args): void
    {
        self::exec([$this->binary(), ...$args]);
    }

    /**
     * @param list<string> $includes
     * @param list<string> $files
     */
    public function descriptorSet(array $includes, array $files): FileDescriptorSet
    {
        $out = tempnam(sys_get_temp_dir(), 'ycds');
        if ($out === false) {
            throw new GeneratorException('Cannot create temp file');
        }
        try {
            $args = ['--include_imports', '--include_source_info', "--descriptor_set_out=$out"];
            foreach ([...$includes, $this->includeDir()] as $i) {
                $args[] = "-I$i";
            }
            $this->run([...$args, ...$files]);
            $set = new FileDescriptorSet();
            $set->mergeFromString((string) file_get_contents($out));

            return $set;
        } finally {
            @unlink($out);
        }
    }

    /** @param list<string> $files */
    public function phpOut(FileDescriptorSet $set, array $files, string $outDir): void
    {
        $in = tempnam(sys_get_temp_dir(), 'ycds');
        if ($in === false) {
            throw new GeneratorException('Cannot create temp file');
        }
        try {
            file_put_contents($in, $set->serializeToString());
            $this->run(["--descriptor_set_in=$in", "--php_out=$outDir", ...$files]);
        } finally {
            @unlink($in);
        }
    }

    /** @param list<string> $cmd */
    private static function exec(array $cmd): void
    {
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($p)) {
            throw new GeneratorException('Cannot start ' . $cmd[0]);
        }
        // ponytail: sequential reads, can deadlock if stdout fills the pipe; our commands print little to stdout
        $stderr = stream_get_contents($pipes[2]);
        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($p);
        if ($code !== 0) {
            throw new GeneratorException(sprintf('%s failed (exit %d): %s', $cmd[0], $code, trim((string) $stderr)));
        }
    }
}
