<?php

declare(strict_types=1);

use YcSdk\Tests\Support\ServerCall;
use YcSdk\Vpc\V1\ListNetworksRequest;
use YcSdk\Vpc\V1\ListNetworksResponse;
use YcSdk\Vpc\V1\Network;

$net = static fn(string $name, ?string $id = null): Network => (new Network())->setId($id ?? "id-$name")->setName($name);

return [
    '/yandex.cloud.vpc.v1.NetworkService/List' => static function (ServerCall $call) use ($net): void {
        $req = new ListNetworksRequest();
        $req->mergeFromString((string) $call->read());
        $token = $req->getPageToken();
        $resp = new ListNetworksResponse();
        switch ($req->getFolderId()) {
            case 'pages':
                [$items, $next] = match ($token) {
                    '' => [[$net('a'), $net('b')], 'p2'],
                    'p2' => [[$net('c')], 'p3'],
                    default => [[], ''],
                };
                break;
            case 'loop':
                [$items, $next] = [[$net('x')], 'same'];
                break;
            case 'dup':
                [$items, $next] = [[$net('web', 'id-1'), $net('web-1', 'id-2'), $net('web', 'id-3')], ''];
                break;
            case 'similar':
                [$items, $next] = $token === ''
                    ? [[$net('web-1'), $net('webb')], 'p2']
                    : [[$net('web', 'id-web')], ''];
                break;
            default:
                [$items, $next] = [[], ''];
        }
        $resp->setNetworks($items)->setNextPageToken($next);
        $call->write($resp->serializeToString());
        $call->finish();
    },
];
