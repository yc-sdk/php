<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use YcSdk\Sdk;
use YcSdk\Vpc\V1\NetworkClient;

$folderId = getenv('YC_FOLDER_ID') ?: throw new RuntimeException('set YC_FOLDER_ID');
// Credentials: YC_IAM_TOKEN, YC_SERVICE_ACCOUNT_KEY_FILE or the metadata service.
$sdk = new Sdk();
$networks = new NetworkClient($sdk);
$name = 'yc-sdk-example-' . time();
$network = $networks->create(folderId: $folderId, name: $name, labels: ['yc-sdk-example' => 'true'])->wait();
try {
    $found = $networks->resolveId(name: $name, folderId: $folderId);
} finally {
    $networks->delete(networkId: $network->getId())->wait();
}
if ($found !== $network->getId()) {
    throw new RuntimeException("resolveId returned $found, expected {$network->getId()}");
}
echo 'created and deleted ', $network->getId(), PHP_EOL;
