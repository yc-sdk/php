<?php

declare(strict_types=1);

use Google\Protobuf\Any;
use Google\Protobuf\Timestamp;
use Google\Rpc\ErrorInfo;
use Google\Rpc\Status;
use YcSdk\Operation\CancelOperationRequest;
use YcSdk\Operation\GetOperationRequest;
use YcSdk\Operation\Operation;
use YcSdk\Tests\Support\ServerCall;
use YcSdk\Vpc\V1\CreateNetworkMetadata;
use YcSdk\Vpc\V1\CreateNetworkRequest;
use YcSdk\Vpc\V1\Network;

$any = static fn(\Google\Protobuf\Internal\Message $m): Any => (new Any())->setTypeUrl('type.googleapis.com/' . \Google\Protobuf\DescriptorPool::getGeneratedPool()->getDescriptorByClassName($m::class)->getFullName())->setValue($m->serializeToString());
$network = static fn(): Network => (new Network())->setId('net1')->setName('n');
$op = static function (string $id, bool $done = false) use ($any): Operation {
    return (new Operation())->setId($id)->setDescription('create')->setCreatedAt((new Timestamp())->setSeconds(1700000000))
        ->setDone($done)->setMetadata($any((new CreateNetworkMetadata())->setNetworkId('net1')));
};
$truncated = static fn(): Any => (new Any())->setTypeUrl('x')->setValue("\x0a\x05ab");

return [
    '/yandex.cloud.vpc.v1.NetworkService/Create' => static function (ServerCall $call) use ($any, $network, $op, $truncated): void {
        $req = new CreateNetworkRequest();
        $req->mergeFromString((string) $call->read());
        $name = $req->getName();
        $o = $op($name);
        if ($name === 'done-now') {
            $o->setDone(true)->setResponse($any($network()));
        } elseif ($name === 'bad-metadata') {
            $o->setMetadata($truncated());
        } elseif ($name === 'bad-response') {
            $o->setDone(true)->setResponse($truncated());
        }
        $call->write($o->serializeToString());
        $call->finish();
    },
    '/yandex.cloud.vpc.v1.NetworkService/Delete' => static function (ServerCall $call) use ($any): void {
        $call->read();
        $o = (new Operation())->setId('del')->setDone(true)->setResponse($any(new \Google\Protobuf\GPBEmpty()));
        $call->write($o->serializeToString());
        $call->finish();
    },
    '/yandex.cloud.operation.OperationService/Get' => static function (ServerCall $call) use ($any, $network, $op, $truncated): void {
        /** @var array<string, int> $gets */
        static $gets = [];
        $req = new GetOperationRequest();
        $req->mergeFromString((string) $call->read());
        $id = $req->getOperationId();
        $gets[$id] = ($gets[$id] ?? 0) + 1;
        $o = $op($id);
        switch ($id) {
            case 'done-after-2':
                if ($gets[$id] >= 2) {
                    $o->setDone(true)->setResponse($any($network()));
                }
                break;
            case 'fails':
                $o->setDone(true)->setError((new Status())->setCode(9)->setMessage('boom')
                    ->setDetails([$any((new ErrorInfo())->setReason('R'))]));
                break;
            case 'slow':
                usleep(1_000_000);
                break;
            case 'no-response':
                $o->setDone(true);
                break;
            case 'deadline':
                $call->finish(4, 'deadline');

                return;
            case 'gone':
                $call->finish(5, 'not found');

                return;
            case 'bad-response':
                $o->setDone(true)->setResponse($truncated());
                break;
        }
        $call->write($o->serializeToString());
        $call->finish();
    },
    '/yandex.cloud.operation.OperationService/Cancel' => static function (ServerCall $call) use ($op): void {
        $req = new CancelOperationRequest();
        $req->mergeFromString((string) $call->read());
        $o = $op($req->getOperationId(), true)->setError((new Status())->setCode(1)->setMessage('cancelled'));
        $call->write($o->serializeToString());
        $call->finish();
    },
];
