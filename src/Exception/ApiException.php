<?php

declare(strict_types=1);

namespace YcSdk\Exception;

use Google\Protobuf\Any;
use Google\Protobuf\Internal\Message;
use Google\Rpc\BadRequest;
use Google\Rpc\DebugInfo;
use Google\Rpc\ErrorInfo;
use Google\Rpc\Help;
use Google\Rpc\LocalizedMessage;
use Google\Rpc\PreconditionFailure;
use Google\Rpc\QuotaFailure;
use Google\Rpc\RequestInfo;
use Google\Rpc\ResourceInfo;
use Google\Rpc\RetryInfo;
use Google\Rpc\Status;

/** Non-OK gRPC status of an API call. */
final class ApiException extends YcException
{
    public const NAMES = ['OK', 'CANCELLED', 'UNKNOWN', 'INVALID_ARGUMENT', 'DEADLINE_EXCEEDED', 'NOT_FOUND', 'ALREADY_EXISTS',
        'PERMISSION_DENIED', 'RESOURCE_EXHAUSTED', 'FAILED_PRECONDITION', 'ABORTED', 'OUT_OF_RANGE', 'UNIMPLEMENTED',
        'INTERNAL', 'UNAVAILABLE', 'DATA_LOSS', 'UNAUTHENTICATED'];

    /** Detail types from google/rpc/error_details.proto, keyed by type_url. */
    private const DETAIL_CLASSES = [
        'type.googleapis.com/google.rpc.ErrorInfo' => ErrorInfo::class,
        'type.googleapis.com/google.rpc.RetryInfo' => RetryInfo::class,
        'type.googleapis.com/google.rpc.DebugInfo' => DebugInfo::class,
        'type.googleapis.com/google.rpc.QuotaFailure' => QuotaFailure::class,
        'type.googleapis.com/google.rpc.PreconditionFailure' => PreconditionFailure::class,
        'type.googleapis.com/google.rpc.BadRequest' => BadRequest::class,
        'type.googleapis.com/google.rpc.RequestInfo' => RequestInfo::class,
        'type.googleapis.com/google.rpc.ResourceInfo' => ResourceInfo::class,
        'type.googleapis.com/google.rpc.Help' => Help::class,
        'type.googleapis.com/google.rpc.LocalizedMessage' => LocalizedMessage::class,
    ];

    /** @param list<Any> $anyDetails */
    public function __construct(
        int $code,
        string $message,
        public readonly string $requestId,
        public readonly ?string $serverTraceId,
        public readonly string $method,
        public readonly string $endpoint,
        private readonly array $anyDetails = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function codeName(): string
    {
        return self::NAMES[$this->getCode()] ?? 'UNKNOWN';
    }

    /** @return list<Any> */
    public function details(): array
    {
        return $this->anyDetails;
    }

    /** @return list<Message> */
    public function decodedDetails(): array
    {
        $decoded = [];
        foreach ($this->anyDetails as $any) {
            $class = self::DETAIL_CLASSES[$any->getTypeUrl()] ?? null;
            if ($class === null) {
                continue;
            }
            $message = new $class();
            try {
                $message->mergeFromString($any->getValue());
            } catch (\Exception) {
                continue; // malformed detail is skipped
            }
            $decoded[] = $message;
        }

        return $decoded;
    }

    /**
     * @internal
     * @param array<string, list<string>> $initialMetadata
     * @param array<string, list<string>> $trailers
     */
    public static function fromStatus(
        int $code,
        string $message,
        array $initialMetadata,
        array $trailers,
        string $requestId,
        string $method,
        string $endpoint,
    ): self {
        $details = [];
        $raw = $trailers['grpc-status-details-bin'][0] ?? '';
        $status = new Status();
        try {
            $status->mergeFromString($raw);
            $details = iterator_to_array($status->getDetails(), false);
        } catch (\Exception) {
            // Malformed status details are dropped: the status code and message still apply.
        }

        return new self(
            $code,
            $message,
            $requestId,
            $initialMetadata['x-server-trace-id'][0] ?? $trailers['x-server-trace-id'][0] ?? null,
            $method,
            $endpoint,
            $details,
        );
    }
}
