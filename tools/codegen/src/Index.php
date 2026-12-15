<?php

declare(strict_types=1);

namespace YcSdk\Codegen;

use Google\Protobuf\Internal\DescriptorProto;
use Google\Protobuf\Internal\FileDescriptorProto;
use Google\Protobuf\Internal\FileDescriptorSet;

/** Lookup of messages, enums and source comments over a descriptor set. */
final class Index
{
    /** @var array<string, FileDescriptorProto> */
    private array $files = [];
    /** @var array<string, DescriptorProto> */
    private array $messages = [];
    /** @var array<string, string> message full name => file */
    private array $messageFile = [];
    /** @var array<string, list<int>> message full name => source path */
    private array $messagePath = [];
    /** @var array<string, true> */
    private array $enums = [];
    /** @var array<string, array<string, string>> file => path key => comment */
    private array $comments = [];

    public function __construct(FileDescriptorSet $set)
    {
        foreach ($set->getFile() as $f) {
            $name = $f->getName();
            $this->files[$name] = $f;
            $this->comments[$name] = [];
            $info = $f->getSourceCodeInfo();
            foreach ($info?->getLocation() ?? [] as $loc) {
                $text = $loc->getLeadingComments() !== '' ? $loc->getLeadingComments() : $loc->getTrailingComments();
                if ($text !== '') {
                    $this->comments[$name][implode(',', iterator_to_array($loc->getPath(), false))] = self::clean($text);
                }
            }
            $prefix = $f->getPackage() === '' ? '' : $f->getPackage() . '.';
            $i = 0;
            foreach ($f->getMessageType() as $m) {
                $this->addMessage($name, $prefix, $m, [4, $i]);
                $i++;
            }
            foreach ($f->getEnumType() as $e) {
                $this->enums[$prefix . $e->getName()] = true;
            }
        }
    }

    public function file(string $name): FileDescriptorProto
    {
        return $this->files[$name] ?? throw new GeneratorException("Unknown proto file $name");
    }

    public function message(string $fullName): DescriptorProto
    {
        return $this->messages[$fullName] ?? throw new GeneratorException("Unknown message $fullName");
    }

    /** @return list<string> */
    public function messageNames(): array
    {
        return array_map('strval', array_keys($this->messages));
    }

    public function isEnum(string $fullName): bool
    {
        return isset($this->enums[$fullName]);
    }

    public function hasMessage(string $fullName): bool
    {
        return isset($this->messages[$fullName]);
    }

    public function messageComment(string $fullName): string
    {
        $this->message($fullName);

        return $this->comments[$this->messageFile[$fullName]][implode(',', $this->messagePath[$fullName])] ?? '';
    }

    public function fieldComment(string $messageFullName, int $fieldIndex): string
    {
        $this->message($messageFullName);

        return $this->comments[$this->messageFile[$messageFullName]][implode(',', [...$this->messagePath[$messageFullName], 2, $fieldIndex])] ?? '';
    }

    public function serviceComment(string $file, int $serviceIndex, ?int $methodIndex = null): string
    {
        $path = $methodIndex === null ? [6, $serviceIndex] : [6, $serviceIndex, 2, $methodIndex];

        return $this->comments[$file][implode(',', $path)] ?? '';
    }

    /** @param list<int> $path */
    private function addMessage(string $file, string $prefix, DescriptorProto $m, array $path): void
    {
        $full = $prefix . $m->getName();
        $this->messages[$full] = $m;
        $this->messageFile[$full] = $file;
        $this->messagePath[$full] = $path;
        foreach ($m->getEnumType() as $e) {
            $this->enums[$full . '.' . $e->getName()] = true;
        }
        $j = 0;
        foreach ($m->getNestedType() as $n) {
            $this->addMessage($file, $full . '.', $n, [...$path, 3, $j]);
            $j++;
        }
    }

    private static function clean(string $text): string
    {
        $lines = array_map(static fn(string $l) => str_starts_with($l, ' ') ? substr($l, 1) : $l, explode("\n", $text));

        return trim(implode("\n", $lines));
    }
}
