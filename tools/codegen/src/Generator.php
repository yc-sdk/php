<?php

declare(strict_types=1);

namespace YcSdk\Codegen;

use YcSdk\Codegen\Model\Kind;

/** Runs the whole pipeline (design 2.3); touches the output directory only after every check passed. */
final class Generator
{
    /**
     * @param list<string> $extraIncludes
     * @param list<string> $vendorClassDirs
     */
    public function __construct(
        private readonly Protoc $protoc,
        private readonly string $protoRoot,
        private readonly array $extraIncludes,
        private readonly string $srcDir,
        private readonly string $outDir,
        private readonly array $vendorClassDirs,
        private readonly string $endpointsDir,
    ) {}

    /** @return array{areas: int, clients: int, files: int} */
    public function run(): array
    {
        Options::assertPureProtobuf();
        $tmp = sys_get_temp_dir() . '/ycgen' . bin2hex(random_bytes(8));
        self::mkdir($tmp);
        try {
            // cloudapi/ also holds third_party/: only yandex/** are ours
            $targets = array_values(array_filter(Protoc::targets($this->protoRoot), static fn(string $f): bool => str_starts_with($f, 'yandex/')));
            $set = $this->protoc->descriptorSet([$this->protoRoot, ...$this->extraIncludes], $targets);
            Rewriter::apply($set, $targets);
            $endpoints = $this->endpoints($set, $targets);

            $this->phpOut($set, $targets, $tmp);
            self::assertGoogleMetadata("$tmp/core");
            self::assertGoogleMetadata("$tmp/areas");

            $names = self::generatedNames($tmp);
            $streaming = [];
            $clients = $this->clients($set, $targets, $tmp, $names, $streaming);
            $this->assertNoSrcCollisions($names);

            $graph = AreaGraph::build($set, $targets);
            $this->replace($tmp, AreaGraph::render($graph), RuntimeData::render($endpoints['prefixes'], $endpoints['snapshot'], $streaming));

            return ['areas' => count($graph), 'clients' => $clients, 'files' => self::countFiles($this->outDir)];
        } finally {
            self::rmrf($tmp);
        }
    }

    /**
     * @param list<string> $targets
     * @return array{prefixes: array<string, string>, snapshot: array<string, string>}
     */
    private function endpoints(\Google\Protobuf\Internal\FileDescriptorSet $set, array $targets): array
    {
        $services = EndpointMap::services($set, $targets);
        $methods = [];
        foreach ($services as $service => $info) {
            foreach ($info['methods'] as $m) {
                $methods[] = "$service.$m";
            }
        }
        $overridesFile = $this->endpointsDir . '/overrides.json';
        $harvestedFile = $this->endpointsDir . '/harvested.json';
        try {
            $overrides = EndpointData::parseOverrides(EndpointData::load($overridesFile), $methods);
        } catch (GeneratorException $e) {
            throw new GeneratorException("$overridesFile: " . $e->getMessage(), 0, $e);
        }
        try {
            $harvested = EndpointData::parseHarvested(EndpointData::load($harvestedFile));
        } catch (GeneratorException $e) {
            throw new GeneratorException("$harvestedFile: " . $e->getMessage(), 0, $e);
        }
        EndpointMap::check($services, $overrides, $harvested);

        return EndpointMap::fold($services, $overrides, $harvested);
    }

    /**
     * @param list<string> $targets
     */
    private function phpOut(\Google\Protobuf\Internal\FileDescriptorSet $set, array $targets, string $tmp): void
    {
        $core = array_values(array_filter($targets, Layout::isCore(...)));
        $areas = array_values(array_diff($targets, $core));
        foreach (['core' => $core, 'areas' => $areas] as $dir => $files) {
            self::mkdir("$tmp/$dir");
            if ($files !== []) {
                $this->protoc->phpOut($set, $files, "$tmp/$dir");
            }
        }
    }

    /**
     * @param list<string> $targets
     * @param array<string, string> $names
     * @param list<array{string, string}> $streaming
     */
    private function clients(\Google\Protobuf\Internal\FileDescriptorSet $set, array $targets, string $tmp, array &$names, array &$streaming): int
    {
        $index = new Index($set);
        $classMap = ClassMap::scan(["$tmp/core", "$tmp/areas", ...$this->vendorClassDirs]);
        $modeler = new ServiceModeler($index, $classMap);
        $tables = new RequiredTables($index, $classMap);
        $n = 0;
        foreach ($targets as $file) {
            if (count($index->file($file)->getService()) === 0) {
                continue;
            }
            $root = Layout::isCore($file) ? 'core' : 'areas';
            foreach ($modeler->clients($file) as $client) {
                $rel = str_replace('\\', '/', ltrim($client->namespace, '\\')) . '/' . $client->className;
                self::claim($names, substr($rel, strlen('YcSdk/')), $root);
                $dir = "$tmp/$root/" . dirname($rel);
                self::mkdir($dir);
                if (file_put_contents("$tmp/$root/$rel.php", ClientEmitter::emit($client, $tables->table($client->requestProtos))) === false) {
                    throw new GeneratorException("Cannot write $tmp/$root/$rel.php");
                }
                foreach ($client->methods as $m) {
                    if (in_array($m->kind, [Kind::ServerStreaming, Kind::ClientStreaming, Kind::Bidi], true)) {
                        $streaming[] = [$client->service, $m->rpc];
                    }
                }
                $n++;
            }
        }

        return $n;
    }

    /**
     * Case-insensitive FQCN => file of everything protoc wrote (design 6.7).
     *
     * @return array<string, string>
     */
    private static function generatedNames(string $tmp): array
    {
        $seen = [];
        foreach (['core', 'areas'] as $root) {
            foreach (self::phpFiles("$tmp/$root/YcSdk") as $path) {
                self::claim($seen, substr($path, strlen("$tmp/$root/YcSdk/"), -4), $root);
            }
        }

        return $seen;
    }

    /** @param array<string, string> $seen */
    private static function claim(array &$seen, string $rel, string $root): void
    {
        $here = "$root/YcSdk/$rel.php";
        $key = strtolower($rel);
        if (isset($seen[$key])) {
            throw new GeneratorException(sprintf('Class YcSdk\\%s is generated twice (case-insensitive): %s and %s', str_replace('/', '\\', $rel), $seen[$key], $here));
        }
        $seen[$key] = $here;
    }

    /**
     * First segments of generated names must not clash with top-level src/ entries.
     *
     * @param array<string, string> $seen
     */
    private function assertNoSrcCollisions(array $seen): void
    {
        $first = [];
        foreach ($seen as $key => $file) {
            $first[explode('/', $key)[0]] ??= $file;
        }
        foreach (scandir($this->srcDir) ?: [] as $entry) {
            $name = strtolower(preg_replace('/\.php$/', '', $entry) ?? $entry);
            if ($entry !== '.' && $entry !== '..' && isset($first[$name])) {
                throw new GeneratorException(sprintf('Top-level name %s in src/ (%s) collides with generated %s', $name, $entry, $first[$name]));
            }
        }
    }

    /** Stage next to outDir (same filesystem), then swap with rename(): outDir is never half-written. */
    private function replace(string $tmp, string $areasPhp, string $runtimePhp): void
    {
        $out = rtrim($this->outDir, '/');
        $suffix = bin2hex(random_bytes(6));
        $staged = dirname($out) . "/.generated.new-$suffix";
        $aside = dirname($out) . "/.generated.old-$suffix";
        try {
            self::mkdir($staged);
            foreach (['core', 'areas'] as $root) {
                self::copy("$tmp/$root/YcSdk", "$staged/$root");
            }
            if (file_put_contents("$staged/areas.php", $areasPhp) === false) {
                throw new GeneratorException("Cannot write $staged/areas.php");
            }
            if (file_put_contents("$staged/runtime.php", $runtimePhp) === false) {
                throw new GeneratorException("Cannot write $staged/runtime.php");
            }
            $hadOld = file_exists($out);
            if ($hadOld && !rename($out, $aside)) {
                throw new GeneratorException("Cannot move $out aside");
            }
            if (!rename($staged, $out)) {
                if ($hadOld) {
                    rename($aside, $out);
                }
                throw new GeneratorException("Cannot move $staged to $out");
            }
        } finally {
            self::rmrf($staged);
            self::rmrf($aside);
        }
    }

    /** Every Google metadata class referenced by generated files must come from google/protobuf or google/common-protos. */
    public static function assertGoogleMetadata(string $dir): void
    {
        foreach (self::phpFiles($dir) as $file) {
            if (preg_match_all('/\\\\GPBMetadata\\\\Google\\\\[\w\\\\]+(?=::initOnce)/', (string) file_get_contents($file), $m)) {
                foreach ($m[0] as $class) {
                    if (!class_exists($class)) {
                        throw new GeneratorException("No metadata class $class (referenced from $file) in google/protobuf or google/common-protos");
                    }
                }
            }
        }
    }

    /** @return list<string> */
    private static function phpFiles(string $dir): array
    {
        $out = [];
        if (is_dir($dir)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
                if ($f instanceof \SplFileInfo && $f->isFile() && str_ends_with($f->getFilename(), '.php')) {
                    $out[] = $f->getPathname();
                }
            }
        }
        sort($out);

        return $out;
    }

    private static function countFiles(string $dir): int
    {
        $n = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            $n += $f instanceof \SplFileInfo && $f->isFile() ? 1 : 0;
        }

        return $n;
    }

    private static function mkdir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new GeneratorException("Cannot create $dir");
        }
    }

    // copy, not rename: the temp dir may be on another filesystem
    private static function copy(string $from, string $to): void
    {
        self::mkdir($to);
        if (!is_dir($from)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $f) {
            if (!$f instanceof \SplFileInfo) {
                continue;
            }
            $dest = $to . '/' . substr($f->getPathname(), strlen($from) + 1);
            if ($f->isDir()) {
                self::mkdir($dest);
            } elseif (!@copy($f->getPathname(), $dest)) {
                throw new GeneratorException("Cannot copy {$f->getPathname()} to $dest");
            }
        }
    }

    private static function rmrf(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            if ($f instanceof \SplFileInfo) {
                $ok = $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
                if (!$ok) {
                    throw new GeneratorException("Cannot delete {$f->getPathname()}");
                }
            }
        }
        if (!@rmdir($dir)) {
            throw new GeneratorException("Cannot delete $dir");
        }
    }
}
