<?php

declare(strict_types=1);

namespace YcSdk\Codegen;

/** Runs probe jobs in the current process over ext-grpc (endpoint-data design 6.1). */
final class ProbeWorker
{
    public static function channel(string $address, ?string $rootCert): \Grpc\Channel
    {
        return new \Grpc\Channel($address, ['credentials' => \Grpc\ChannelCredentials::createSsl($rootCert)]);
    }

    /**
     * One unary call with an empty request. fromServer: the response carried metadata, so it did not come from the client.
     *
     * @return array{code: int, fromServer: bool, details: string, message: ?string}
     */
    public static function call(\Grpc\Channel $channel, string $path, float $deadline): array
    {
        $call = new \Grpc\Call($channel, $path, \Grpc\Timeval::now()->add(new \Grpc\Timeval((int) ($deadline * 1_000_000))));
        /** @var object{message: ?string, metadata: ?array<string, mixed>, status: ?object{code: int, details: string, metadata: ?array<string, mixed>}} $r */
        $r = $call->startBatch([
            \Grpc\OP_SEND_INITIAL_METADATA => [],
            \Grpc\OP_SEND_MESSAGE => ['message' => ''],
            \Grpc\OP_SEND_CLOSE_FROM_CLIENT => true,
            \Grpc\OP_RECV_INITIAL_METADATA => true,
            \Grpc\OP_RECV_MESSAGE => true,
            \Grpc\OP_RECV_STATUS_ON_CLIENT => true,
        ]);
        $status = $r->status ?? null;

        return [
            'code' => $status->code ?? 2,
            'fromServer' => ($status->metadata ?? []) !== [] || ($r->metadata ?? []) !== [],
            'details' => $status->details ?? '',
            'message' => \is_string($r->message ?? null) ? $r->message : null,
        ];
    }

    /**
     * @param array{deadline: float, delays: list<float>, rootCert: ?string, jobs: list<array{address: string, path: string}>} $input
     * @return list<array{code: int, fromServer: bool, details: string}>
     */
    public static function run(array $input): array
    {
        $channels = [];
        $out = [];
        foreach ($input['jobs'] as $job) {
            $channel = $channels[$job['address']] ??= self::channel($job['address'], $input['rootCert']);
            $delays = $input['delays'];
            while (true) {
                $r = self::call($channel, $job['path'], $input['deadline']);
                if (Probe::classify($r['code'], $r['fromServer']) !== ProbeOutcome::Retry || $delays === []) {
                    break;
                }
                usleep((int) (array_shift($delays) * 1_000_000));
            }
            $out[] = ['code' => $r['code'], 'fromServer' => $r['fromServer'], 'details' => $r['details']];
        }
        foreach ($channels as $channel) {
            $channel->close();
        }

        return $out;
    }
}
