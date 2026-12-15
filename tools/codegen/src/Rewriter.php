<?php

declare(strict_types=1);

namespace YcSdk\Codegen;

use Google\Protobuf\Internal\FileDescriptorSet;
use Google\Protobuf\Internal\FileOptions;

final class Rewriter
{
    /** @param list<string> $targets */
    public static function apply(FileDescriptorSet $set, array $targets): void
    {
        $isTarget = array_flip($targets);
        $packages = [];
        foreach ($set->getFile() as $f) {
            $name = $f->getName();
            if (!isset($isTarget[$name])) {
                continue;
            }
            $ns = Layout::namespace($name);
            $dir = dirname($name);
            $pkg = $f->getPackage();
            if (isset($packages[$dir]) && $packages[$dir] !== $pkg) {
                throw new GeneratorException(sprintf('Folder %s has several proto packages: %s and %s', $dir, $packages[$dir], $pkg));
            }
            $packages[$dir] = $pkg;

            if (Layout::isCore($name)) {
                foreach ($f->getDependency() as $dep) {
                    if (str_starts_with($dep, 'yandex/cloud/') && !Layout::isCore($dep)) {
                        throw new GeneratorException("Core file $name imports area file $dep");
                    }
                }
            }

            $o = $f->getOptions() ?? new FileOptions();
            $o->setPhpNamespace($ns);
            $o->setPhpMetadataNamespace($ns . '\\GPBMetadata');
            $f->setOptions($o);
        }
    }
}
