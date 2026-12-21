<?php

declare(strict_types=1);

namespace YcSdk\Internal;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;

/**
 * OpenTelemetry client spans (design 5.4). Touches OpenTelemetry classes only when a span is started,
 * so it is never loaded with `tracing: false`.
 *
 * @internal
 */
final class Tracing
{
    /**
     * Starts a client span and injects W3C context into $metadata.
     *
     * @param array<string, list<string>> $metadata
     * @return \Closure(int): void ends the span with the gRPC status code (idempotent)
     */
    public function start(string $service, string $method, string $address, #[\SensitiveParameter] array &$metadata): \Closure
    {
        $pos = strrpos($address, ':');
        $host = $pos === false ? $address : substr($address, 0, $pos);
        $attributes = ['rpc.system' => 'grpc', 'rpc.service' => $service, 'rpc.method' => $method, 'server.address' => $host];
        if ($pos !== false) {
            $attributes['server.port'] = (int) substr($address, $pos + 1);
        }
        $span = Globals::tracerProvider()->getTracer('yc-sdk')->spanBuilder("$service/$method")
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setAttributes($attributes)
            ->startSpan();

        $carrier = [];
        Globals::propagator()->inject($carrier, null, $span->storeInContext(Context::getCurrent()));
        /** @var array<string, string> $carrier */
        foreach ($carrier as $name => $value) {
            $metadata[strtolower($name)] = [$value];
        }

        $ended = false;

        return static function (int $code) use ($span, &$ended): void {
            if ($ended) {
                return;
            }
            $ended = true;
            $span->setAttribute('rpc.grpc.status_code', $code);
            if ($code !== 0) {
                $span->setStatus(StatusCode::STATUS_ERROR);
            }
            $span->end();
        };
    }
}
