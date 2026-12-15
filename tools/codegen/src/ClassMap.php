<?php

declare(strict_types=1);

namespace YcSdk\Codegen;

/** Maps proto names to PHP classes by scanning protoc PHP output. */
final class ClassMap
{
    private const MARKER = '/^ \* (?:Generated from protobuf message|Protobuf type) <code>([\w.]+)<\/code>$/m';

    /**
     * @param list<string> $dirs
     * @return array<string, string> proto name => '\FQCN'
     */
    public static function scan(array $dirs): array
    {
        $files = [];
        foreach ($dirs as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
                if ($f instanceof \SplFileInfo && $f->isFile() && str_ends_with($f->getFilename(), '.php')) {
                    $files[] = $f->getPathname();
                }
            }
        }
        sort($files);

        $map = [];
        $from = [];
        foreach ($files as $file) {
            $src = (string) file_get_contents($file);
            if (!preg_match(self::MARKER, $src, $m)) {
                continue;
            }
            if (!preg_match('/^namespace\s+([\w\\\\]+);/m', $src, $ns) || !preg_match('/^(?:final\s+|abstract\s+)?class\s+(\w+)/m', $src, $cls)) {
                throw new GeneratorException("Cannot find namespace or class in $file");
            }
            if (isset($map[$m[1]])) {
                throw new GeneratorException(sprintf('Proto name %s is defined in both %s and %s', $m[1], $from[$m[1]], $file));
            }
            $map[$m[1]] = '\\' . $ns[1] . '\\' . $cls[1];
            $from[$m[1]] = $file;
        }

        return $map;
    }
}
