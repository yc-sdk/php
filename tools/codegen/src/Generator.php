<?php

declare(strict_types=1);

namespace YcSdk\Codegen;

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
    ) {}

    /** @return array{areas: int, clients: int, files: int} */
    public function run(): array
    {
        Options::assertPureProtobuf();
        $tmp = sys_get_temp_dir() . '/ycgen' . bin2hex(random_bytes(8));
        mkdir($tmp);
        try {
            // cloudapi/ also holds third_party/: only yandex/** are ours
            $targets = array_values(array_filter(Protoc::targets($this->protoRoot), static fn(string $f): bool => str_starts_with($f, 'yandex/')));
            $set = $this->protoc->descriptorSet([$this->protoRoot, ...$this->extraIncludes], $targets);
            Rewriter::apply($set, $targets);

            $this->phpOut($set, $targets, $tmp);
            self::assertGoogleMetadata("$tmp/core");
            self::assertGoogleMetadata("$tmp/areas");

            $names = self::generatedNames($tmp);
            $clients = $this->clients($set, $targets, $tmp, $names);
            $this->assertNoSrcCollisions($names);

            $graph = AreaGraph::build($set, $targets);
            $this->replace($tmp, AreaGraph::render($graph));

            return ['areas' => count($graph), 'clients' => $clients, 'files' => self::countFiles($this->outDir)];
        } finally {
            self::rmrf($tmp);
        }
    }

    /**
     * @param list<string> $targets
     */
    private function phpOut(\Google\Protobuf\Internal\FileDescriptorSet $set, array $targets, string $tmp): void
    {
        $core = array_values(array_filter($targets, Layout::isCore(...)));
        $areas = array_values(array_diff($targets, $core));
        foreach (['core' => $core, 'areas' => $areas] as $dir => $files) {
            mkdir("$tmp/$dir");
            if ($files !== []) {
                $this->protoc->phpOut($set, $files, "$tmp/$dir");
            }
        }
    }

    /**
     * @param list<string> $targets
     * @param array<string, string> $names
     */
    private function clients(\Google\Protobuf\Internal\FileDescriptorSet $set, array $targets, string $tmp, array &$names): int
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
                if (!is_dir($dir) && !mkdir($dir, 0777, true)) {
                    throw new GeneratorException("Cannot create $dir");
                }
                file_put_contents("$tmp/$root/$rel.php", ClientEmitter::emit($client, $tables->table($client->requestProtos)));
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

    private function replace(string $tmp, string $areasPhp): void
    {
        self::rmrf($this->outDir);
        foreach (['core', 'areas'] as $root) {
            self::copy("$tmp/$root/YcSdk", "{$this->outDir}/$root");
        }
        file_put_contents("{$this->outDir}/areas.php", $areasPhp);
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

    // copy, not rename: the temp dir may be on another filesystem
    private static function copy(string $from, string $to): void
    {
        if (!is_dir($from)) {
            mkdir($to, 0777, true);

            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $f) {
            if (!$f instanceof \SplFileInfo) {
                continue;
            }
            $dest = $to . '/' . substr($f->getPathname(), strlen($from) + 1);
            if ($f->isDir()) {
                mkdir($dest, 0777, true);
            } else {
                if (!is_dir(dirname($dest))) {
                    mkdir(dirname($dest), 0777, true);
                }
                copy($f->getPathname(), $dest);
            }
        }
        if (!is_dir($to)) {
            mkdir($to, 0777, true);
        }
    }

    private static function rmrf(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            if ($f instanceof \SplFileInfo) {
                $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
        }
        rmdir($dir);
    }
}
