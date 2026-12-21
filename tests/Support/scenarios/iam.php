<?php

declare(strict_types=1);

use YcSdk\Iam\V1\CreateIamTokenResponse;
use YcSdk\Tests\Support\ServerCall;

return [
    '/yandex.cloud.iam.v1.IamTokenService/Create' => static function (ServerCall $call): void {
        $call->read();
        $call->write((new CreateIamTokenResponse())->setIamToken('t')->serializeToString());
        $call->finish();
    },
];
