<?php

declare(strict_types=1);

use YcSdk\Endpoint\ApiEndpoint;
use YcSdk\Endpoint\ListApiEndpointsRequest;
use YcSdk\Endpoint\ListApiEndpointsResponse;
use YcSdk\Tests\Support\ServerCall;

return [
    '/yandex.cloud.endpoint.ApiEndpointService/List' => static function (ServerCall $call): void {
        if (isset($call->metadata()['x-sleep'])) {
            sleep(5);
        }
        $request = new ListApiEndpointsRequest();
        $request->mergeFromString((string) $call->read());
        $second = $request->getPageToken() === 'p2';
        $response = (new ListApiEndpointsResponse())
            ->setEndpoints([(new ApiEndpoint())->setId($second ? 'kms-crypto' : 'compute')->setAddress($second ? 'k:443' : 'c:443')])
            ->setNextPageToken($second && !isset($call->metadata()['x-loop']) ? '' : 'p2');
        $call->write($response->serializeToString());
        $call->finish();
    },
];
