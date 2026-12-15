<?php

declare(strict_types=1);

namespace YcSdk\Codegen;

use Google\Protobuf\Internal\DescriptorProto;
use Google\Protobuf\Internal\FieldDescriptorProto;

/** Per-client required tables (design 4.7): which messages the runtime validates, and which fields of them. */
final class RequiredTables
{
    private const TYPE_MESSAGE = 11;

    /** @var ?array<string, true> messages with a required field or a field leading to such a message */
    private ?array $checked = null;

    /** @param array<string, string> $classMap */
    public function __construct(private readonly Index $index, private readonly array $classMap) {}

    /**
     * @param list<string> $roots
     *
     * @return array<string, array{string, list<array{string, string, bool, bool}>}> '\FQCN' => [proto name, [proto field, getter, required, descend]]
     */
    public function table(array $roots): array
    {
        $checked = $this->checked();
        $table = [];
        $queue = $roots;
        $seen = [];
        while ($queue !== []) {
            $name = array_pop($queue);
            if (isset($seen[$name]) || !isset($checked[$name])) {
                continue;
            }
            $seen[$name] = true;
            $fields = [];
            foreach ($this->fields($name) as [$f, $target]) {
                $required = !ServiceModeler::isRealOneof($f) && Options::isRequired($f);
                $descend = $target !== null && isset($checked[$target]);
                if ($required || $descend) {
                    $fields[] = [$f->getName(), 'get' . ServiceModeler::accessorSuffix($f->getName()), $required, $descend];
                }
                if ($descend) {
                    $queue[] = $target;
                }
            }
            $class = $this->classMap[$name] ?? throw new GeneratorException("No PHP class for $name");
            $table[$class] = [$name, $fields];
        }
        ksort($table);

        return $table;
    }

    /** @return array<string, true> */
    private function checked(): array
    {
        if ($this->checked !== null) {
            return $this->checked;
        }
        $checked = [];
        $targets = [];
        foreach ($this->index->messageNames() as $name) {
            if ($this->index->message($name)->getOptions()?->getMapEntry()) {
                continue;
            }
            foreach ($this->fields($name) as [$f, $target]) {
                if (!ServiceModeler::isRealOneof($f) && Options::isRequired($f)) {
                    $checked[$name] = true;
                }
                if ($target !== null) {
                    $targets[$name][] = $target;
                }
            }
        }
        // ponytail: repeats full passes until stable (depth of the message graph); a reverse-edge worklist if this ever shows in profiles
        do {
            $changed = false;
            foreach ($targets as $name => $list) {
                if (!isset($checked[$name]) && array_filter($list, static fn(string $t) => isset($checked[$t])) !== []) {
                    $checked[$name] = true;
                    $changed = true;
                }
            }
        } while ($changed);

        return $this->checked = $checked;
    }

    /**
     * Fields of a message with the message they descend into: the field type, or the map value type.
     *
     * @return list<array{FieldDescriptorProto, ?string}>
     */
    private function fields(string $name): array
    {
        $msg = $this->index->message($name);
        $out = [];
        foreach ($msg->getField() as $f) {
            $out[] = [$f, $this->target($name, $msg, $f)];
        }

        return $out;
    }

    private function target(string $name, DescriptorProto $msg, FieldDescriptorProto $f): ?string
    {
        if ($f->getType() !== self::TYPE_MESSAGE) {
            return null;
        }
        $entry = ServiceModeler::mapEntry($this->index, $name, $msg, $f);
        $type = $entry === null ? $f : $entry->getField()[1];

        return $type->getType() === self::TYPE_MESSAGE ? ltrim($type->getTypeName(), '.') : null;
    }
}
