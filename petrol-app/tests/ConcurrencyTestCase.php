<?php

namespace Tests;

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Miles\PlatformClient\Testing\InteractsWithPlatform;
use Symfony\Component\Process\Process;

/**
 * Real concurrency on PostgreSQL. Data is committed (truncated between
 * tests, not rolled back) so that worker processes, each with their own
 * connection, see it. Skipped on any other database, and refused on a
 * database whose name does not end in "_test".
 */
abstract class ConcurrencyTestCase extends BaseTestCase
{
    use DatabaseTruncation;
    use InteractsWithPlatform;

    protected function setUp(): void
    {
        parent::setUp();
        $connection = config('database.default');
        $database = (string) config("database.connections.{$connection}.database");
        if ($connection !== 'pgsql') {
            $this->markTestSkipped('Concurrency is tested on PostgreSQL only (DB_CONNECTION=pgsql).');
        }
        if (! str_ends_with($database, '_test')) {
            $this->fail("Refusing to run concurrency tests against {$database}: use a database ending in _test.");
        }
        $this->withoutVite();
    }

    /**
     * Start every job at the same moment in its own process and collect
     * what each one reported.
     *
     * @param  list<array{action: string, user: string, args: array<string, mixed>}>  $jobs
     * @return list<array<string, mixed>>
     */
    protected function race(array $jobs): array
    {
        $db = config('database.connections.pgsql');
        $env = [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => (string) $db['host'],
            'DB_PORT' => (string) $db['port'],
            'DB_DATABASE' => (string) $db['database'],
            'DB_USERNAME' => (string) $db['username'],
            'DB_PASSWORD' => (string) $db['password'],
            'DB_URL' => '',
            // Outbox rows are what is checked; nothing is delivered.
            'QUEUE_CONNECTION' => 'null',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'PLATFORM_APPLICATION' => 'petrol',
        ];
        $startAt = microtime(true) + 4.0;
        $organization = $this->platform()->organization('acme');
        $processes = [];
        foreach ($jobs as $job) {
            $payload = base64_encode(json_encode($job + ['start_at' => $startAt, 'organization' => $organization], JSON_THROW_ON_ERROR));
            $process = new Process([PHP_BINARY, base_path('tests/Concurrency/worker.php'), $payload], base_path(), $env, null, 120);
            $process->start();
            $processes[] = $process;
        }
        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            $decoded = json_decode(trim($process->getOutput()), true);
            if (! is_array($decoded)) {
                $this->fail('A worker crashed: '.$process->getErrorOutput().$process->getOutput());
            }
            $results[] = $decoded;
        }

        return $results;
    }
}
