<?php

declare(strict_types=1);

use YcSdk\Endpoint\ApiEndpoint;
use YcSdk\Endpoint\ListApiEndpointsResponse;
use YcSdk\Tests\Support\ServerCall;

return [
    '/yandex.cloud.endpoint.ApiEndpointService/List' => static function (ServerCall $call): void {
        $call->read();
        $call->write((new ListApiEndpointsResponse())->setEndpoints([
            (new ApiEndpoint())->setId('compute')->setAddress('c:443'),
            (new ApiEndpoint())->setId('iam')->setAddress('i:443'),
        ])->serializeToString());
        $call->finish();
    },
];
