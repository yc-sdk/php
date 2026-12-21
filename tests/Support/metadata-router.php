<?php

declare(strict_types=1);

// Router for `php -S`. State dir is in YC_HTTP_DIR; config.json: {"fail": N, "failStatus": 500, "status": 200, "body": "..."}.
$dir = (string) getenv('YC_HTTP_DIR');
/** @var array{fail?: int, failStatus?: int, status?: int, body?: string} $config */
$config = json_decode((string) @file_get_contents("$dir/config.json"), true) ?: [];
$headers = [];
foreach (getallheaders() as $k => $v) {
    $headers[strtolower((string) $k)] = $v;
}
$path = parse_url(is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);
$line = json_encode(['path' => $path, 'headers' => $headers]) . "\n";
$journal = "$dir/requests.jsonl";
$fh = fopen("$dir/lock", 'c');
if ($fh !== false) {
    flock($fh, LOCK_EX);
}
$n = count(file($journal) ?: []);
file_put_contents($journal, $line, FILE_APPEND);
if ($fh !== false) {
    flock($fh, LOCK_UN);
}

$fail = $n < ($config['fail'] ?? 0);
http_response_code($fail ? ($config['failStatus'] ?? 500) : ($config['status'] ?? 200));
header('Content-Type: application/json');
echo $fail ? '{}' : ($config['body'] ?? '{"access_token":"m","expires_in":3600,"token_type":"Bearer"}');
