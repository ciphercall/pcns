<?php

use App\Console\Commands\LinkTransport;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// Exercise the real Hub HTTP kernel in an isolated process without sharing either project's database.
if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'testing') {
    exit(1);
}
require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config([
    'database.default' => 'sqlite',
    'database.connections.sqlite.database' => ':memory:',
    'database.connections.sqlite.url' => null,
    'cache.default' => 'array',
    'queue.default' => 'sync',
    'app.key' => 'base64:'.base64_encode(random_bytes(32)),
]);
DB::purge();
foreach (glob(database_path('migrations/*.php')) as $file) {
    (require $file)->up();
}
$input = json_decode(fgets(STDIN), true);
app(LinkTransport::class)->register($input);
$kernel = app(Illuminate\Contracts\Http\Kernel::class);
while ($line = fgets(STDIN)) {
    [$url,$method,$headers,$raw] = json_decode($line, true);
    $server = [];
    foreach ($headers as $key => $values) {
        $key = strtoupper(str_replace('-', '_', $key));
        $server[($key === 'CONTENT_TYPE' ? '' : 'HTTP_').$key] = $values[0];
    }
    $r = Request::create($url, $method, [], [], [], $server, $raw);
    $response = $kernel->handle($r);
    echo json_encode([$response->getStatusCode(), $response->getContent()])."\n";
    $kernel->terminate($r, $response);
}
