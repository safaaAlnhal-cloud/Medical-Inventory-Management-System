<?php

namespace Tests\Performance;

use App\Enums\TransactionType;
use App\Models\Batch;
use App\Models\Item;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransactionService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Two storekeepers issue the LAST unit of an item at the same moment, from two separate PHP
 * processes (issue-worker.php) on a real MySQL database. The item row is locked while an issue
 * is recorded (StockService::lockItems), so exactly one must succeed and the other must be
 * refused, and the batch must never go below zero. Repeated ROUNDS times.
 *
 *     php vendor/bin/phpunit -c phpunit.mysql.xml tests/Performance
 */
class ConcurrentIssueTest extends TestCase
{
    private const ROUNDS = 20;

    public function test_two_issues_of_the_last_unit_at_the_same_moment_let_exactly_one_through(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('The concurrency test runs on MySQL: phpunit -c phpunit.mysql.xml tests/Performance');
        }

        Artisan::call('migrate:fresh');
        $users = User::factory()->count(2)->create();
        $service = app(TransactionService::class);

        $results = ['issued' => 0, 'refused' => 0, 'negative' => 0];
        for ($round = 1; $round <= self::ROUNDS; $round++) {
            $item = Item::factory()->create(['name' => "Last unit {$round}"]);
            $receipt = $service->recordIncoming([
                'itemId' => $item->id, 'batchNumber' => "L-{$round}", 'quantity' => 1, 'unitCost' => 5,
                'date' => today()->toDateString(),
            ], $users[0]);

            $outputs = $this->runAtTheSameMoment($users, $item->id, $receipt->batch_id);

            sort($outputs);
            $this->assertSame(['issued', 'refused'], $outputs, "Round {$round}");
            $quantity = Batch::findOrFail($receipt->batch_id)->quantity;
            $this->assertSame(0, $quantity, "Round {$round}");
            $this->assertSame(1, Transaction::where('item_id', $item->id)->where('type', TransactionType::Outgoing)->count());

            $results['issued']++;
            $results['refused']++;
            $results['negative'] += $quantity < 0 ? 1 : 0;
        }

        $this->write($results);
    }

    /** @return list<string> what each worker printed */
    private function runAtTheSameMoment($users, int $itemId, int $batchId): array
    {
        // Each worker needs ~1 s to boot the app; both then start at the same instant.
        $startAt = sprintf('%.6F', microtime(true) + 3);
        $env = [...getenv(), ...$this->databaseEnv()];

        $workers = [];
        foreach ($users as $user) {
            $command = [PHP_BINARY, __DIR__.'/issue-worker.php', (string) $user->id, (string) $itemId, (string) $batchId, $startAt];
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
            $workers[] = [$process, $pipes];
        }

        $outputs = [];
        foreach ($workers as [$process, $pipes]) {
            $output = trim(stream_get_contents($pipes[1]).stream_get_contents($pipes[2]));
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            $outputs[] = $output;
        }

        return $outputs;
    }

    /** The test database, so the workers do not use the one in .env. */
    private function databaseEnv(): array
    {
        $mysql = config('database.connections.mysql');

        return [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_URL' => '',
            'DB_HOST' => $mysql['host'], 'DB_PORT' => (string) $mysql['port'],
            'DB_DATABASE' => $mysql['database'], 'DB_USERNAME' => $mysql['username'], 'DB_PASSWORD' => (string) $mysql['password'],
            'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync',
        ];
    }

    private function write(array $results): void
    {
        $lines = [
            '# Concurrent issues of the last unit',
            '',
            sprintf('Run %s on MySQL %s. Two separate processes issue the last unit of an item at the same moment, %d rounds.',
                now()->toDateTimeString(), DB::scalar('select version()'), self::ROUNDS),
            '',
            '| Rounds | Issues recorded | Issues refused | Batches below zero |',
            '|---:|---:|---:|---:|',
            sprintf('| %d | %d | %d | %d |', self::ROUNDS, $results['issued'], $results['refused'], $results['negative']),
        ];

        $dir = storage_path('app/performance');
        is_dir($dir) || mkdir($dir, 0777, true);
        file_put_contents("{$dir}/concurrent-issues.md", implode("\n", $lines)."\n");
    }
}
