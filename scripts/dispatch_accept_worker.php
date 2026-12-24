<?php
$root = dirname(__DIR__);
$dbName = $argv[1] ?? '';
$token = $argv[2] ?? '';
$rideId = $argv[3] ?? '';
if ($dbName === '' || $token === '' || $rideId === '') {
    echo json_encode(['status' => 0, 'body' => ['message' => 'bad args']]);
    exit(1);
}
ob_start();
putenv('APP_ENV=testing');
putenv('DB_CONNECTION=mysql');
putenv("DB_DATABASE={$dbName}");
putenv('CACHE_STORE=array');
putenv('QUEUE_CONNECTION=sync');
putenv('SESSION_DRIVER=array');
putenv('ABLY_KEY=');
$_ENV['APP_ENV'] = 'testing';
$_ENV['DB_CONNECTION'] = 'mysql';
$_ENV['DB_DATABASE'] = $dbName;
$_ENV['CACHE_STORE'] = 'array';
$_ENV['QUEUE_CONNECTION'] = 'sync';
$_ENV['SESSION_DRIVER'] = 'array';
$_ENV['ABLY_KEY'] = '';
$_SERVER['APP_ENV'] = 'testing';
$_SERVER['DB_CONNECTION'] = 'mysql';
$_SERVER['DB_DATABASE'] = $dbName;

require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
config(['database.connections.mysql.database' => $dbName, 'cache.default' => 'array', 'queue.default' => 'sync', 'services.ably.key' => '']);
Illuminate\Support\Facades\DB::purge('mysql');
Illuminate\Support\Facades\DB::reconnect('mysql');

$request = Illuminate\Http\Request::create("/api/v1/driver/dispatch/offers/{$rideId}/accept", 'POST', [], [], [], [
    'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
    'HTTP_ACCEPT' => 'application/json',
]);
$response = $app->handle($request);
$body = json_decode((string) $response->getContent(), true);
ob_end_clean();
echo json_encode(['status' => $response->getStatusCode(), 'body' => $body], JSON_UNESCAPED_UNICODE);
