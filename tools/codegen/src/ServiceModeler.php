<?php

declare(strict_types=1);

namespace YcSdk\Codegen;

use Google\Protobuf\Internal\DescriptorProto;
use Google\Protobuf\Internal\FieldDescriptorProto;
use Google\Protobuf\Internal\MethodDescriptorProto;
use YcSdk\Codegen\Model\Client;
use YcSdk\Codegen\Model\Kind;
use YcSdk\Codegen\Model\Method;
use YcSdk\Codegen\Model\OneofGroup;
use YcSdk\Codegen\Model\Param;

/** Builds the client model of a proto file's services. */
final class ServiceModeler
{
    private const OPERATION = 'yandex.cloud.operation.Operation';
    private const EMPTY = 'google.protobuf.Empty';
    private const ANY = '\Google\Protobuf\Any';
    private const RESERVED = ['options', 'request'];
    private const WRAPPERS = [
        'google.protobuf.DoubleValue' => 'float',
        'google.protobuf.FloatValue' => 'float',
        'google.protobuf.Int64Value' => 'int',
        'google.protobuf.UInt64Value' => 'int',
        'google.protobuf.Int32Value' => 'int',
        'google.protobuf.UInt32Value' => 'int',
        'google.protobuf.BoolValue' => 'bool',
        'google.protobuf.StringValue' => 'string',
        'google.protobuf.BytesValue' => 'string',
    ];
    private const SCALARS = [
        1 => 'float', 2 => 'float', 3 => 'int', 4 => 'int', 5 => 'int', 6 => 'int', 7 => 'int', 8 => 'bool',
        9 => 'string', 12 => 'string', 13 => 'int', 15 => 'int', 16 => 'int', 17 => 'int', 18 => 'int',
    ];
    private const TYPE_MESSAGE = 11;
    private const TYPE_ENUM = 14;

    /** @param array<string, string> $classMap */
    public function __construct(private readonly Index $index, private readonly array $classMap) {}

    /** @return list<Client> */
    public function clients(string $protoFile): array
    {
        $file = $this->index->file($protoFile);
        $package = $file->getPackage();
        $clients = [];
        $si = 0;
        foreach ($file->getService() as $service) {
            $methods = [];
            $mi = 0;
            foreach ($service->getMethod() as $rpc) {
                $methods[] = $this->method($package, $this->index->serviceComment($protoFile, $si, $mi), $rpc);
                $mi++;
            }
            $requestProtos = [];
            foreach ($service->getMethod() as $rpc) {
                $kind = $this->kind($rpc);
                if (in_array($kind, [Kind::Unary, Kind::Operation, Kind::ServerStreaming], true)) {
                    $requestProtos[ltrim($rpc->getInputType(), '.')] = true;
                }
            }
            $name = $service->getName();
            $base = str_ends_with($name, 'Service') && $name !== 'Service' ? substr($name, 0, -7) : $name;
            $clients[] = new Client(
                Layout::namespace($protoFile),
                $base . 'Client',
                ($package === '' ? '' : $package . '.') . $name,
                $protoFile,
                $this->index->serviceComment($protoFile, $si),
                $methods,
                array_map('strval', array_keys($requestProtos)),
            );
            $si++;
        }

        return $clients;
    }

    /** protoc PHP rule: '_' is dropped and uppercases the next letter; a letter after a digit is uppercase; the first letter is uppercase. */
    public static function accessorSuffix(string $field): string
    {
        $out = '';
        $upper = true;
        foreach (str_split($field) as $c) {
            if ($c === '_') {
                $upper = true;
                continue;
            }
            $out .= $upper ? strtoupper($c) : $c;
            $upper = ctype_digit($c);
        }

        return $out;
    }

    private function kind(MethodDescriptorProto $rpc): Kind
    {
        return match (true) {
            $rpc->getClientStreaming() && $rpc->getServerStreaming() => Kind::Bidi,
            $rpc->getClientStreaming() => Kind::ClientStreaming,
            $rpc->getServerStreaming() => Kind::ServerStreaming,
            ltrim($rpc->getOutputType(), '.') === self::OPERATION => Kind::Operation,
            default => Kind::Unary,
        };
    }

    private function method(string $package, string $service, MethodDescriptorProto $rpc): Method
    {
        $kind = $this->kind($rpc);
        $input = ltrim($rpc->getInputType(), '.');
        $params = [];
        $oneofs = [];
        if (!in_array($kind, [Kind::ClientStreaming, Kind::Bidi], true) && $input !== self::EMPTY) {
            [$params, $oneofs] = $this->params($input);
        }
        $metadata = null;
        $response = null;
        if ($kind === Kind::Operation) {
            [$metadata, $response] = $this->operation($package, $rpc);
        }

        return new Method(
            $rpc->getName(),
            lcfirst($rpc->getName()),
            $kind,
            $this->class($input),
            // the Operation message lives in core, outside the fixture's class map; its class follows from the layout
            $kind === Kind::Operation ? '\YcSdk\Operation\Operation' : $this->class(ltrim($rpc->getOutputType(), '.')),
            $params,
            $oneofs,
            $metadata,
            $response,
            null,
            $service,
            $rpc->getOptions()?->getDeprecated() ?? false,
        );
    }

    /** @return array{0: ?string, 1: ?string} */
    private function operation(string $package, MethodDescriptorProto $rpc): array
    {
        $op = Options::operation($rpc);
        if ($op === null) {
            return [self::ANY, self::ANY];
        }
        $metadata = $op['metadata'] === '' ? null : $this->class($this->resolve($package, $op['metadata']));
        $response = $op['response'] === '' || $op['response'] === self::EMPTY ? null : $this->class($this->resolve($package, $op['response']));

        return [$metadata, $response];
    }

    /** Protobuf name resolution: full name first, then relative to the package, climbing scopes. */
    private function resolve(string $package, string $name): string
    {
        if ($this->index->hasMessage($name)) {
            return $name;
        }
        $scope = $package === '' ? [] : explode('.', $package);
        while ($scope !== []) {
            if ($this->index->hasMessage(implode('.', $scope) . '.' . $name)) {
                return implode('.', $scope) . '.' . $name;
            }
            array_pop($scope);
        }

        throw new GeneratorException("Cannot resolve type $name from package $package");
    }

    private function class(string $proto): string
    {
        return $this->classMap[$proto] ?? throw new GeneratorException("No PHP class for $proto");
    }

    /** @return array{0: list<Param>, 1: list<OneofGroup>} */
    private function params(string $request): array
    {
        $msg = $this->index->message($request);
        $required = [];
        $rest = [];
        $groups = [];
        $i = 0;
        foreach ($msg->getField() as $f) {
            $real = $f->hasOneofIndex() && !$f->getProto3Optional();
            $param = $this->param($request, $msg, $i, $f, !$real && Options::isRequired($f));
            if ($real) {
                $groups[$f->getOneofIndex()][] = $param->name;
            }
            if ($param->required) {
                $required[] = $param;
            } else {
                $rest[] = $param;
            }
            $i++;
        }
        $oneofs = [];
        foreach ($groups as $idx => $names) {
            $oneofs[] = new OneofGroup($request . '.' . $msg->getOneofDecl()[$idx]->getName(), $names);
        }

        return [[...$required, ...$rest], $oneofs];
    }

    private function param(string $request, DescriptorProto $msg, int $index, FieldDescriptorProto $f, bool $required): Param
    {
        $suffix = self::accessorSuffix($f->getName());
        $name = lcfirst($suffix);
        if ($name === 'this') {
            throw new GeneratorException("Field $request.{$f->getName()} maps to reserved parameter name 'this'");
        }
        if (in_array($name, self::RESERVED, true)) {
            $name .= 'Field';
        }
        $docType = null;
        $enumClass = null;
        $setter = 'set' . $suffix;
        $entry = $this->mapEntry($request, $msg, $f);
        if ($entry !== null) {
            $native = 'array';
            $docType = sprintf('array<%s, %s>', $this->elementDoc($entry->getField()[0]), $this->elementDoc($entry->getField()[1]));
        } elseif ($f->getLabel() === 3) {
            $native = 'array';
            $docType = sprintf('list<%s>', $this->elementDoc($f));
            $enumClass = $f->getType() === self::TYPE_ENUM ? $this->class(ltrim($f->getTypeName(), '.')) : null;
        } else {
            $native = $this->nativeType($f);
            if ($f->getType() === self::TYPE_ENUM) {
                $enumClass = $this->class(ltrim($f->getTypeName(), '.'));
            }
            if ($f->getType() === self::TYPE_MESSAGE && isset(self::WRAPPERS[ltrim($f->getTypeName(), '.')])) {
                $setter .= 'Unwrapped';
            }
        }

        return new Param(
            $name,
            $f->getName(),
            $native,
            $docType,
            $required,
            $setter,
            $this->index->fieldComment($request, $index),
            $f->getOptions()?->getDeprecated() ?? false,
            $enumClass,
        );
    }

    private function mapEntry(string $request, DescriptorProto $msg, FieldDescriptorProto $f): ?DescriptorProto
    {
        if ($f->getLabel() !== 3 || $f->getType() !== self::TYPE_MESSAGE) {
            return null;
        }
        $type = ltrim($f->getTypeName(), '.');
        if (!str_starts_with($type, $request . '.')) {
            return null;
        }
        $entry = $this->index->message($type);

        return $entry->getOptions()?->getMapEntry() ? $entry : null;
    }

    /** Native (non-repeated) type of a field: scalar, wrapper scalar, or message class. */
    private function nativeType(FieldDescriptorProto $f): string
    {
        $type = $f->getType();
        if ($type === self::TYPE_ENUM) {
            return 'int';
        }
        if ($type === self::TYPE_MESSAGE) {
            $name = ltrim($f->getTypeName(), '.');

            return self::WRAPPERS[$name] ?? $this->class($name);
        }

        return self::SCALARS[$type] ?? throw new GeneratorException("Unsupported field type $type of {$f->getName()}");
    }

    /** Element type inside list<...> / array<K, V>: messages keep their class (wrappers are not unwrapped). */
    private function elementDoc(FieldDescriptorProto $f): string
    {
        return $f->getType() === self::TYPE_MESSAGE ? $this->class(ltrim($f->getTypeName(), '.')) : $this->nativeType($f);
    }
}
