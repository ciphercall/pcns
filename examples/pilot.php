<?php

use GuzzleHttp\Client;

// Run from a trusted local CLI only. Never embed the service secret in a browser.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__).'/vendor/autoload.php';

$key = getenv('PCNS_KEY_ID');
$secret = getenv('PCNS_SECRET');
if (! $key || ! $secret) {
    fwrite(STDERR, "Set PCNS_KEY_ID and PCNS_SECRET first.\n");
    exit(1);
}
$client = new Client([
    'base_uri' => 'http://127.0.0.1:8001/api/v1/',
    'headers' => ['X-PCNS-Key-Id' => $key, 'Accept' => 'application/json'],
    'allow_redirects' => false, 'timeout' => 5, 'http_errors' => false,
]);
$ts = time();
$body = file_get_contents(__DIR__.'/settlement.json');
$res = $client->post('events', ['body' => $body, 'headers' => [
    'Content-Type' => 'application/json',
    'X-PCNS-Timestamp' => (string) $ts,
    'X-PCNS-Signature' => 'sha256='.hash_hmac('sha256', $ts.'.'.$body, $secret),
]]);
echo $res->getStatusCode().' '.$res->getBody().PHP_EOL;
if (! in_array($res->getStatusCode(), [200, 202])) {
    exit(1);
}
$claims = ['sub' => 53, 'app' => 'transport', 'company_ref' => '3', 'aud' => 'inbox', 'iat' => $ts, 'exp' => $ts + 300];
$data = rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=');
$token = $data.'.'.hash_hmac('sha256', 'pcns.'.$data, $secret);
for ($i = 0; $i < 10; $i++) {
    $inbox = $client->get('notifications', ['headers' => ['Authorization' => 'Bearer '.$token]]);
    $json = json_decode($inbox->getBody(), true);
    if ($inbox->getStatusCode() !== 200 || ! empty($json['data'])) {
        break;
    }
    usleep(500000);
}
echo $inbox->getStatusCode().' '.json_encode($json, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT).PHP_EOL;
if (empty($json['data'])) {
    exit(1);
}
