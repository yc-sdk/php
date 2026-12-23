<?php

declare(strict_types=1);

namespace YcSdk\Codegen;

/** Classified result of one probe call (endpoint-data design 6.3). */
enum ProbeOutcome: string
{
    case Present = 'present';
    case Absent = 'absent';
    case Retry = 'retry';
    case Network = 'network';
    case Inconclusive = 'inconclusive';
}
