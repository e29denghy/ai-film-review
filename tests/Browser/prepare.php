<?php

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$file = config('database.connections.sqlite.database');
if ($app->configurationIsCached() || ! app()->environment('testing') || filled(config('database.connections.sqlite.url')) || config('database.default') !== 'sqlite' || config('review.enabled')
 || dirname($file) !== storage_path('framework/testing') || ! preg_match('/^browser-[a-f0-9]+\.sqlite$/D', basename($file))
 || ! getenv('REVIEW_TEST_PASS') || ! fopen($file, 'x')) {
    throw new RuntimeException('需要独立临时库');
}
Artisan::call('migrate', ['--force' => true]);
User::create(['name' => 'Browser', 'email' => 'studio@example.test', 'password' => getenv('REVIEW_TEST_PASS')]);
