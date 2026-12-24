<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use YcSdk\Sdk;
use YcSdk\Vpc\V1\NetworkClient;

$folderId = getenv('YC_FOLDER_ID') ?: throw new RuntimeException('set YC_FOLDER_ID');
// Credentials: YC_IAM_TOKEN, YC_SERVICE_ACCOUNT_KEY_FILE or the metadata service.
$sdk = new Sdk();
$networks = new NetworkClient($sdk);
foreach ($networks->listAll(folderId: $folderId) as $network) {
    echo $network->getId(), ' ', $network->getName(), PHP_EOL;
}
