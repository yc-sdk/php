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
        $seen = [];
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
            if (isset($seen[$token])) {
                break; // repeated token: stop paging, a missing id surfaces as EndpointException
            }
            $seen[$token] = true;
        } while ($token !== '');

        return $table;
    }
}
