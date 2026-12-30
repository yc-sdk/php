<?php

declare(strict_types=1);

namespace YcSdk\Codegen;

/**
 * Finds the breaking changes between two dumps of the public API. Callers pass named arguments only,
 * so parameter names matter and their order does not. An untyped value counts as `mixed`.
 *
 * @phpstan-type Param array{type: ?string, doc: ?string, optional: bool, variadic: bool, byRef: bool}
 * @phpstan-type Method array{static: bool, params: array<string, Param>, return: ?string, doc: ?string, field: ?string}
 * @phpstan-type Property array{type: ?string, readonly: bool, static: bool}
 * @phpstan-type ClassInfo array{kind: 'class'|'interface'|'enum'|'trait', final: bool, abstract: bool, parents: list<string>, methods: array<string, Method>, constants: array<string, string>, properties: array<string, Property>}
 * @phpstan-type Dump array<string, ClassInfo>
 */
final class ApiDiff
{
    /**
     * @param Dump $old
     * @param Dump $new
     * @return list<string> Markdown lines, sorted by class name
     */
    public static function breaks(array $old, array $new): array
    {
        ksort($old);
        $lines = [];
        foreach ($old as $name => $class) {
            if (!isset($new[$name])) {
                $lines[] = "`{$name}` removed";
            } else {
                array_push($lines, ...self::classBreaks($name, $class, $new[$name]));
            }
        }

        return array_map(static fn(string $line): string => str_replace('YcSdk\\', '', $line), $lines);
    }

    /** @return list<string> top-level members of a union, `?T` → T, null; no leading backslashes */
    public static function union(string $type): array
    {
        $type = (string) preg_replace('/(?<![\w\\\\])\\\\/', '', trim($type));
        if (str_starts_with($type, '?')) {
            return [substr($type, 1), 'null'];
        }
        $members = [''];
        $depth = 0;
        foreach (str_split($type) as $char) {
            $depth += match ($char) {
                '<', '(', '{', '[' => 1,
                '>', ')', '}', ']' => -1,
                default => 0,
            };
            if ($char === '|' && $depth === 0) {
                $members[] = '';
            } else {
                $members[count($members) - 1] .= $char;
            }
        }

        return array_map(trim(...), $members);
    }

    /**
     * @param ClassInfo $old
     * @param ClassInfo $new
     * @return list<string>
     */
    private static function classBreaks(string $name, array $old, array $new): array
    {
        if ($old['kind'] !== $new['kind']) {
            $article = in_array($new['kind'], ['interface', 'enum'], true) ? 'an' : 'a';

            return ["`{$name}`: is now {$article} {$new['kind']}"];
        }
        $lines = [];
        foreach (['final', 'abstract'] as $modifier) {
            if ($new[$modifier] && !$old[$modifier]) {
                $lines[] = "`{$name}`: class became {$modifier}";
            }
        }
        foreach (array_diff($old['parents'], $new['parents']) as $parent) {
            $lines[] = "`{$name}`: no longer a `{$parent}`";
        }

        // A user's implementation of an interface lacks the methods of a new parent.
        if ($old['kind'] === 'interface') {
            foreach (array_diff($new['parents'], $old['parents']) as $parent) {
                $lines[] = "`{$name}`: now extends `{$parent}`";
            }
        }

        $removed = array_keys(array_diff_key($old['methods'], $new['methods']));
        if ($removed !== []) {
            $lines[] = "`{$name}`: methods removed: " . implode(', ', $removed);
        }
        // Users implement interfaces, so any change to a method of one breaks them.
        $interface = $old['kind'] === 'interface';
        foreach ($new['methods'] as $method => $info) {
            $label = "`{$name}::{$method}()`";
            $before = $old['methods'][$method] ?? null;
            if ($interface) {
                if ($before !== $info) {
                    $lines[] = "{$label}: interface method " . ($before === null ? 'added' : 'changed');
                }
            } elseif ($before !== null) {
                array_push($lines, ...self::methodBreaks($label, $before, $info));
            }
        }

        foreach ($old['constants'] as $constant => $value) {
            $after = $new['constants'][$constant] ?? null;
            if ($after === null) {
                $lines[] = "`{$name}`: constant `{$constant}` removed";
            } elseif ($after !== $value) {
                $lines[] = "`{$name}`: constant `{$constant}` changed `{$value}` → `{$after}`";
            }
        }

        foreach ($old['properties'] as $property => $info) {
            $after = $new['properties'][$property] ?? null;
            if ($after === null) {
                $lines[] = "`{$name}`: property `\${$property}` removed";
                continue;
            }
            if ($info['static'] !== $after['static']) {
                $lines[] = "`{$name}::\${$property}`: became " . ($after['static'] ? 'static' : 'non-static');
            }
            if ($after['readonly'] && !$info['readonly']) {
                $lines[] = "`{$name}`: property `\${$property}` became readonly";
            }
            $from = $info['type'] ?? 'mixed';
            $to = $after['type'] ?? 'mixed';
            // A readonly property is only read, so it may narrow like a result.
            if (!self::within($to, $from) || (!$info['readonly'] && !self::within($from, $to))) {
                $lines[] = "`{$name}`: property `\${$property}`: type `{$from}` → `{$to}`";
            }
        }

        return $lines;
    }

    /**
     * @param Method $old
     * @param Method $new
     * @return list<string>
     */
    private static function methodBreaks(string $label, array $old, array $new): array
    {
        $lines = [];
        if ($old['static'] !== $new['static']) {
            $lines[] = "{$label}: became " . ($new['static'] ? 'static' : 'non-static');
        }
        foreach ($old['params'] as $param => $before) {
            $after = $new['params'][$param] ?? null;
            if ($after === null) {
                $lines[] = "{$label}: parameter `\${$param}` removed";
                continue;
            }
            if ($before['byRef'] !== $after['byRef'] || $before['variadic'] !== $after['variadic']) {
                $lines[] = "{$label}: parameter `\${$param}`: passing mode changed";
                continue;
            }
            if ($before['optional'] && !$after['optional']) {
                $lines[] = "{$label}: parameter `\${$param}` became required";
            }
            $change = self::typeChange($before['type'], $after['type'], $before['doc'], $after['doc'], result: false);
            if ($change !== null) {
                $lines[] = "{$label}: parameter `\${$param}`: type {$change}";
            }
        }
        foreach (array_diff_key($new['params'], $old['params']) as $param => $added) {
            if (!$added['optional'] && !$added['variadic']) {
                $lines[] = "{$label}: new required parameter `\${$param}`";
            }
        }
        $change = self::typeChange($old['return'], $new['return'], $old['doc'], $new['doc'], result: true);
        if ($change !== null) {
            $lines[] = "{$label}: return type {$change}";
        }
        if ($old['field'] !== null && $new['field'] !== null && $old['field'] !== $new['field']) {
            $lines[] = "{$label}: field type `{$old['field']}` → `{$new['field']}`";
        }

        return $lines;
    }

    /**
     * A parameter may only widen and a result may only narrow. Native and PHPDoc types are checked
     * separately; a native type present on one side only is left to the PHPDoc types if both exist.
     *
     * @return ?string "`old` → `new`" for a breaking change
     */
    private static function typeChange(?string $old, ?string $new, ?string $oldDoc, ?string $newDoc, bool $result): ?string
    {
        $breaks = static fn(string $from, string $to): bool => $result ? !self::within($to, $from) : !self::within($from, $to);
        $documented = $oldDoc !== null && $newDoc !== null;
        if ($documented && $breaks($oldDoc, $newDoc)) {
            return "`{$oldDoc}` → `{$newDoc}`";
        }
        if ($documented && ($old === null || $new === null)) {
            return null;
        }
        $old ??= 'mixed';
        $new ??= 'mixed';

        return $breaks($old, $new) ? "`{$old}` → `{$new}`" : null;
    }

    /** Whether every value of type $inner is also of type $outer, as far as the top-level members tell. */
    private static function within(string $inner, string $outer): bool
    {
        $outer = self::union($outer);

        return in_array('mixed', $outer, true) || array_diff(self::union($inner), $outer) === [];
    }
}
