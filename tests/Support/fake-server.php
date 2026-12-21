<?php

declare(strict_types=1);

// Child process of FakeServer: php fake-server.php <scenario> <journal> <key.pem> <cert.pem>
// Synchronous: one call at a time. Prints the port on stdout.

use YcSdk\Tests\Support\ServerCall;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $scenario, $journalPath, $keyPath, $certPath] = $argv;
/** @var array<string, \Closure(ServerCall): void> $handlers */
$handlers = require __DIR__ . "/scenarios/$scenario.php";

$server = new \Grpc\Server([]);
$port = $server->addSecureHttp2Port(
    'localhost:0',
    \Grpc\ServerCredentials::createSsl(null, (string) file_get_contents($keyPath), (string) file_get_contents($certPath)),
);
$server->start();
$journal = fopen($journalPath, 'a');
if ($journal === false) {
    fwrite(STDERR, "cannot open journal\n");
    exit(1);
}
fwrite(STDOUT, "$port\n");
fflush(STDOUT);

$seen = [];
for ($id = 1;; ++$id) {
    $event = $server->requestCall();
    /** @var array<string, list<string>> $metadata */
    $metadata = $event->metadata;
    $rid = $metadata['x-request-id'][0] ?? '';
    $seen[$rid] = ($seen[$rid] ?? 0) + 1;
    $call = new ServerCall($event->call, $event->method, $metadata, $seen[$rid], $id, $journal);
    try {
        ($handlers[$event->method] ?? static fn(ServerCall $c) => $c->finish(12, 'unimplemented'))($call);
        $call->finish();
    } catch (\Throwable $e) {
        fwrite(STDERR, $e . "\n");
        $call->finish(13, $e->getMessage());
    }
}
