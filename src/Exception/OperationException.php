<?php

declare(strict_types=1);

namespace YcSdk\Exception;

use Google\Protobuf\Any;
use Google\Protobuf\Internal\Message;
use YcSdk\Internal\StatusDetails;

/** A finished operation carrying an error status. */
final class OperationException extends YcException
{
    /** @param list<Any> $anyDetails */
    public function __construct(
        int $code,
        string $message,
        public readonly string $operationId,
        private readonly array $anyDetails = [],
    ) {
        parent::__construct($message, $code);
    }

    public function codeName(): string
    {
        return ApiException::NAMES[$this->getCode()] ?? 'UNKNOWN';
    }

    /** @return list<Any> */
    public function details(): array
    {
        return $this->anyDetails;
    }

    /** @return list<Message> */
    public function decodedDetails(): array
    {
        return StatusDetails::decode($this->anyDetails);
    }
}
