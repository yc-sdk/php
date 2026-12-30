<?php

declare(strict_types=1);

namespace YcSdk\Codegen;

/**
 * Dumps the public API of a package directory for ApiDiff (weekly design §6). The caller installs an
 * autoloader that looks for `YcSdk\` in the directory first. Whatever cannot be loaded is an error:
 * a class silently left out would hide a breaking change.
 *
 * @phpstan-import-type Param from ApiDiff
 * @phpstan-import-type Method from ApiDiff
 * @phpstan-import-type Property from ApiDiff
 * @phpstan-import-type ClassInfo from ApiDiff
 * @phpstan-import-type Dump from ApiDiff
 */
final class ApiDump
{
    /** The PSR-4 roots of `YcSdk\` in composer.json. */
    public const ROOTS = ['src', 'generated/core', 'generated/areas'];

    /** @return Dump */
    public static function package(string $dir): array
    {
        if (!is_dir($dir . '/src')) {
            throw new GeneratorException("{$dir}/src is not a directory");
        }
        $roots = [];
        foreach (self::ROOTS as $root) {
            $path = realpath($dir . '/' . $root);
            if ($path !== false) {
                $roots[] = $path . DIRECTORY_SEPARATOR;
                self::load($path);
            }
        }
        $inPackage = static function (string|false $file) use ($roots): bool {
            foreach ($roots as $root) {
                if ($file !== false && str_starts_with($file, $root)) {
                    return true;
                }
            }

            return false;
        };

        $dump = [];
        foreach ([...get_declared_classes(), ...get_declared_interfaces(), ...get_declared_traits()] as $name) {
            if (!str_starts_with($name, 'YcSdk\\') || str_starts_with($name, 'YcSdk\\Codegen\\')) {
                continue;
            }
            $class = new \ReflectionClass($name);
            if (!$inPackage($class->getFileName())) {
                throw new GeneratorException("{$name} was loaded from outside {$dir}: {$class->getFileName()}");
            }
            if (!self::isInternalName($name) && !str_contains($name, '\\GPBMetadata\\') && !self::isInternal($class->getDocComment())) {
                $dump[$name] = self::describe($class, $inPackage);
            }
        }
        if ($dump === []) {
            throw new GeneratorException("no classes in {$dir}");
        }
        ksort($dump, SORT_STRING);

        return $dump;
    }

    /**
     * The type of the first `$tag` of a docblock as written, but without the spaces around its top-level
     * `:`, `|` and `&`; for `@param` the one of `$param`.
     */
    public static function docType(string $docblock, string $tag, ?string $param = null): ?string
    {
        // A tag's text ends where the next line starts with a tag.
        foreach (preg_split('/^(?=@)/m', self::undecorate($docblock)) ?: [] as $block) {
            if (preg_match('/^' . preg_quote($tag, '/') . '\s+(.*)/s', $block, $match) !== 1) {
                continue;
            }
            $text = trim((string) preg_replace('/\s*\n\s*/', ' ', $match[1]));
            $depth = 0;
            $type = '';
            for ($end = 0, $length = strlen($text); $end < $length; ++$end) {
                $depth += match ($text[$end]) {
                    '<', '(', '{', '[' => 1,
                    '>', ')', '}', ']' => -1,
                    default => 0,
                };
                if ($depth === 0 && ctype_space($text[$end])) {
                    // The type goes on around `:`, `|` and `&`; `&$x` and `&...$x` are a by-reference parameter.
                    if (!str_ends_with($type, ':') && !str_ends_with($type, '|') && !str_ends_with($type, '&')
                        && preg_match('/\G\s*(?:[:|]|&(?!\$|\.\.\.))/', $text, offset: $end) !== 1) {
                        break;
                    }
                    continue; // dropped, so that `A | B` and `A|B` compare equal
                }
                if ($depth < 0) {
                    break;
                }
                $type .= $text[$end];
            }
            if ($param !== null && preg_match('/^\s*&?(\.\.\.)?\$' . preg_quote($param, '/') . '(?!\w)/', substr($text, $end)) !== 1) {
                continue;
            }

            // `@param $name` has no type, while `@return $this` does.
            return $depth !== 0 || $type === '' || ($param !== null && preg_match('/^[&.]*\$/', $type) === 1) ? null : $type;
        }

        return null;
    }

    /** The declaration of the protobuf field behind a generated accessor: label, type and name. */
    public static function field(string $docblock): ?string
    {
        if (preg_match('/Generated from protobuf field <code>(.*?) = .*?<\/code>/s', self::undecorate($docblock), $match) !== 1) {
            return null;
        }

        return (string) preg_replace('/^optional /', '', $match[1]);
    }

    /** Requires every file under a PSR-4 root of `YcSdk\` through the autoloader. */
    private static function load(string $root): void
    {
        // generated/areas/<Area> maps to YcSdk\<Area>, so all three roots map alike.
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        /** @var \SplFileInfo $file */
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $name = 'YcSdk\\' . str_replace('/', '\\', substr($file->getPathname(), strlen($root) + 1, -4));
            try {
                $loaded = class_exists($name) || interface_exists($name, false) || trait_exists($name, false);
            } catch (\Throwable $e) {
                throw new GeneratorException("cannot load {$name} from {$file->getPathname()}: {$e->getMessage()}", 0, $e);
            }
            if (!$loaded) {
                throw new GeneratorException("{$file->getPathname()} does not declare {$name}");
            }
        }
    }

    /**
     * @param \ReflectionClass<object> $class
     * @param \Closure(string|false): bool $inPackage
     * @return ClassInfo
     */
    private static function describe(\ReflectionClass $class, \Closure $inPackage): array
    {
        $public = static fn(\ReflectionMethod|\ReflectionProperty|\ReflectionClassConstant $member): bool
            => $member->isPublic()
                && $inPackage($member->getDeclaringClass()->getFileName())
                && !self::isInternal($member->getDocComment());

        $parents = $class->getInterfaceNames();
        for ($parent = $class->getParentClass(); $parent !== false; $parent = $parent->getParentClass()) {
            $parents[] = $parent->getName();
        }
        $parents = array_values(array_filter($parents, static fn(string $name): bool => !self::isInternalName($name)));
        sort($parents, SORT_STRING);

        $methods = $constants = $properties = [];
        foreach ($class->getMethods() as $method) {
            if ($public($method)) {
                $methods[$method->getName()] = self::method($method);
            }
        }
        foreach ($class->getReflectionConstants() as $constant) {
            if ($public($constant)) {
                $value = $constant->getValue();
                if ($value instanceof \BackedEnum) {
                    $value = $value->value;
                } elseif ($value instanceof \UnitEnum) {
                    // A constant that aliases a case is told apart by the name of the case.
                    $value = $constant->isEnumCase() ? 'case' : $value->name;
                }
                $constants[$constant->getName()] = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
        }
        foreach ($class->getProperties() as $property) {
            if ($public($property)) {
                $properties[$property->getName()] = [
                    'type' => self::type($property->getType()),
                    'readonly' => $property->isReadOnly(),
                    'static' => $property->isStatic(),
                ];
            }
        }
        ksort($methods, SORT_STRING);
        ksort($constants, SORT_STRING);
        ksort($properties, SORT_STRING);

        return [
            'kind' => match (true) {
                $class->isEnum() => 'enum',
                $class->isInterface() => 'interface',
                $class->isTrait() => 'trait',
                default => 'class',
            },
            'final' => $class->isFinal(),
            'abstract' => $class->isAbstract(),
            'parents' => $parents,
            'methods' => $methods,
            'constants' => $constants,
            'properties' => $properties,
        ];
    }

    /** @return Method */
    private static function method(\ReflectionMethod $method): array
    {
        $doc = (string) $method->getDocComment();
        $params = [];
        foreach ($method->getParameters() as $param) {
            $params[$param->getName()] = [
                'type' => self::type($param->getType()),
                'doc' => self::docType($doc, '@param', $param->getName()),
                'optional' => $param->isOptional(),
                'variadic' => $param->isVariadic(),
                'byRef' => $param->isPassedByReference(),
            ];
        }

        return [
            'static' => $method->isStatic(),
            'params' => $params,
            'return' => self::type($method->getReturnType()),
            'doc' => self::docType($doc, '@return'),
            'field' => str_starts_with($method->getName(), 'get') ? self::field($doc) : null,
        ];
    }

    private static function type(?\ReflectionType $type): ?string
    {
        return $type === null ? null : (string) $type;
    }

    private static function isInternalName(string $name): bool
    {
        return str_starts_with($name, 'YcSdk\\Internal\\');
    }

    private static function isInternal(string|false $docblock): bool
    {
        return $docblock !== false && preg_match('/^@internal\b/m', self::undecorate($docblock)) === 1;
    }

    /** A docblock without the comment markers, line by line. */
    private static function undecorate(string $docblock): string
    {
        return (string) preg_replace(['~^\s*/\*\*~', '~\*/\s*$~', '~^[ \t]*(\*[ \t]?)?~m'], '', $docblock);
    }
}
