<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Model;

enum Kind: string
{
    case Unary = 'unary';
    case Operation = 'operation';
    case ServerStreaming = 'serverStreaming';
    case ClientStreaming = 'clientStreaming';
    case Bidi = 'bidiStreaming';
    case Paginate = 'paginate';
    case ResolveId = 'resolveId';
}
