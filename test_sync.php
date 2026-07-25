<?php
require __DIR__.'/vendor/autoload.php';
$app = require_once __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$token = config('services.guru_siswa.token');
$response = \Illuminate\Support\Facades\Http::withToken($token)->get('http://127.0.0.1:8001/api/sync/rombels');
$items = $response->json()['data'] ?? [];
echo "Items count: " . count($items) . "\n";
if (count($items) > 0) {
    echo "First item:\n";
    print_r($items[0]);
}
