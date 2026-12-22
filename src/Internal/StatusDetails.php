<?php

declare(strict_types=1);

namespace YcSdk\Internal;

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

/** @internal */
final class StatusDetails
{
    /** Detail types from google/rpc/error_details.proto, keyed by type_url. */
    private const CLASSES = [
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

    /**
     * Unknown types and malformed elements are skipped.
     *
     * @param list<Any> $details
     * @return list<Message>
     */
    public static function decode(array $details): array
    {
        $decoded = [];
        foreach ($details as $any) {
            $class = self::CLASSES[$any->getTypeUrl()] ?? null;
            if ($class === null) {
                continue;
            }
            $message = new $class();
            try {
                $message->mergeFromString($any->getValue());
            } catch (\Exception) {
                continue;
            }
            $decoded[] = $message;
        }

        return $decoded;
    }
}
