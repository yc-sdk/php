<?php

declare(strict_types=1);

namespace YcSdk\Exception;

/** Waiting for an operation exceeded the timeout; the operation itself may still complete. */
final class OperationTimeoutException extends YcException
{
    public function __construct(public readonly string $operationId, float $timeout, ?\Throwable $previous = null)
    {
        parent::__construct("operation $operationId did not finish within $timeout s", 0, $previous);
    }
}
