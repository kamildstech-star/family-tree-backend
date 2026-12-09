<?php

declare(strict_types=1);

use App\Family\Graph;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$mode, $sync, $actor, $a, $b] = array_slice($argv, 1, 5);
$actor = (int) $actor;
if ($app->environment() !== 'testing' || ! str_ends_with((string) DB::getDatabaseName(), '_test')) {
    throw new RuntimeException('Use only an isolated test database ending in _test.');
}

$conn = (int) DB::selectOne('SELECT CONNECTION_ID() AS value')->value;
if ($mode === 'first') {
    Graph::mutate($actor, function () use ($actor, $a, $b, $sync, $conn) {
        Graph::parentLocked($a, $b, 'father', $actor);
        file_put_contents($sync.'/first-locked', (string) $conn);
        $deadline = microtime(true) + 12;
        while (! is_file($sync.'/release')) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Timed out waiting for the second database connection.');
            }
            usleep(25000);
            clearstatcache();
        }
    });
    echo "committed\n";
    exit;
}
if ($mode !== 'second') {
    throw new RuntimeException('Invalid fixture mode.');
}
file_put_contents($sync.'/second-id', (string) $conn);
try {
    Graph::mutate($actor, fn () => Graph::parentLocked($b, $a, 'father', $actor));
} catch (ValidationException $error) {
    if (str_contains((string) ($error->errors()['relationship'][0] ?? ''), 'ancestry cycle')) {
        echo "cycle rejected\n";
        exit;
    }
    throw $error;
}
throw new RuntimeException('Opposing ancestry edge committed unexpectedly.');
