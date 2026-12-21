<?php

declare(strict_types=1);

namespace YcSdk\Internal;

use YcSdk\CallOptions;
use YcSdk\Endpoint\ListApiEndpointsRequest;
use YcSdk\Endpoint\ListApiEndpointsResponse;

/** @internal */
final class Discovery
{
    /**
     * ApiEndpointService.List without credentials, all pages, 3 s per call.
     *
     * @return array<string, string> id => address
     */
    public static function fetch(Transport $transport): array
    {
        $table = [];
        $token = '';
        do {
            $response = $transport->unary(
                'yandex.cloud.endpoint.ApiEndpointService',
                'List',
                (new ListApiEndpointsRequest())->setPageToken($token),
                ListApiEndpointsResponse::class,
                new CallOptions(timeout: 3.0),
                false,
            );
            foreach ($response->getEndpoints() as $endpoint) {
                $table[$endpoint->getId()] = $endpoint->getAddress();
            }
            $token = $response->getNextPageToken();
        } while ($token !== '');

        return $table;
    }
}
