<?php

declare(strict_types=1);

use Google\Protobuf\Timestamp;
use YcSdk\Iam\V1\CreateIamTokenResponse;
use YcSdk\Tests\Support\ServerCall;

return [
    '/yandex.cloud.iam.v1.IamTokenService/Create' => static function (ServerCall $call): void {
        $call->read();
        if (isset($call->metadata()['x-fail'])) {
            $call->finish(16, 'denied');

            return;
        }
        $response = (new CreateIamTokenResponse())
            ->setIamToken($call->metadata()['x-token'][0] ?? 't')
            ->setExpiresAt((new Timestamp())->setSeconds(time() + (int) ($call->metadata()['x-expires-in'][0] ?? 3600)));
        $call->write($response->serializeToString());
        $call->finish();
    },
];
