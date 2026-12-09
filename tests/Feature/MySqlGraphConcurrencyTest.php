<?php

namespace Tests\Feature;

use App\Family\People;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class MySqlGraphConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_two_real_mysql_writers_cannot_commit_mutually_cyclic_edges(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('This test requires two actual MySQL connections.');
        }
        $this->assertStringEndsWith('_test', DB::getDatabaseName());
        $user = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $a = People::create(['full_name' => 'Fictional A'], $user->id);
        $b = People::create(['full_name' => 'Fictional B'], $user->id);
        $sync = storage_path('framework/testing/graph-'.Str::uuid());
        File::makeDirectory($sync, 0700, true);
        $db = DB::connection()->getConfig();
        $env = [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_URL' => false,
            'DB_HOST' => $db['host'], 'DB_PORT' => (string) $db['port'], 'DB_DATABASE' => $db['database'],
            'DB_USERNAME' => $db['username'], 'DB_PASSWORD' => $db['password'] ?? '',
            'DB_SOCKET' => $db['unix_socket'] ?? '',
        ];
        $args = fn ($mode) => [PHP_BINARY, base_path('tests/fixtures/mysql-graph-writer.php'), $mode, $sync, (string) $user->id, $a, $b];
        $first = new Process($args('first'), base_path(), $env, timeout: 18);
        $second = new Process($args('second'), base_path(), $env, timeout: 18);
        try {
            $first->start();
            $this->waitForFile($sync.'/first-locked', $first);
            $second->start();
            $this->waitForFile($sync.'/second-id', $second);
            $secondId = (int) file_get_contents($sync.'/second-id');
            $this->assertNotSame((int) file_get_contents($sync.'/first-locked'), $secondId);
            $observedWait = false;
            $deadline = microtime(true) + 5;
            do {
                foreach (DB::select('SHOW FULL PROCESSLIST') as $item) {
                    $sql = strtolower($item->Info ?? '');
                    if ((int) $item->Id === $secondId && str_contains($sql, 'family_graph_state') && str_contains($sql, 'for update')) {
                        $observedWait = true;
                        break 2;
                    }
                }
                usleep(25000);
            } while (microtime(true) < $deadline && $second->isRunning());
            $this->assertTrue($observedWait, 'Second connection was not seen waiting on the singleton lock.');
            touch($sync.'/release');
            $this->assertSame(0, $first->wait(), $first->getErrorOutput().$first->getOutput());
            $this->assertSame(0, $second->wait(), $second->getErrorOutput().$second->getOutput());
            $this->assertStringContainsString('committed', $first->getOutput());
            $this->assertStringContainsString('cycle rejected', $second->getOutput());
            $this->assertDatabaseCount('parent_child_relationships', 1);
            $this->assertDatabaseHas('parent_child_relationships', ['parent_id' => $a, 'child_id' => $b]);
        } finally {
            touch($sync.'/release');
            $first->stop(1);
            $second->stop(1);
            File::deleteDirectory($sync);
        }
    }

    private function waitForFile(string $path, Process $process): void
    {
        $deadline = microtime(true) + 5;
        while (! is_file($path) && $process->isRunning() && microtime(true) < $deadline) {
            usleep(25000);
            clearstatcache();
        }
        $this->assertFileExists($path, $process->getErrorOutput().$process->getOutput());
    }
}
