<?php

namespace Tests\Performance;

use App\Enums\TransactionType;
use App\Models\Transaction;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Response times of the main requests on a database holding a year of activity
 * (PerformanceData: 300 items, 5,000 transactions). MySQL only, not part of the normal run:
 *
 *     php vendor/bin/phpunit -c phpunit.mysql.xml tests/Performance
 *
 * Each request runs once to warm up, then RUNS times; the average, fastest and slowest times
 * are written to storage/app/performance/response-times.md. Times are measured inside the
 * application (routing, middleware, database, JSON), without the network.
 */
class ResponseTimeTest extends TestCase
{
    private const RUNS = 10;

    public function test_response_times_of_the_main_requests(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Performance tests run on MySQL: phpunit -c phpunit.mysql.xml tests/Performance');
        }

        Artisan::call('migrate:fresh');
        $started = hrtime(true);
        $data = app(PerformanceData::class);
        $data->build();
        $seconds = (hrtime(true) - $started) / 1e9;

        $this->assertSame(PerformanceData::TRANSACTIONS, Transaction::count());
        $admin = $data->admin->createToken('perf')->plainTextToken;
        $storekeeper = $data->storekeeper->createToken('perf')->plainTextToken;

        $heavy = $data->heavy;
        $oldReceipt = Transaction::where('item_id', $heavy->id)->where('type', TransactionType::Incoming)->orderBy('id')->with('batch')->first();
        $oldIssues = Transaction::where('item_id', $heavy->id)->where('type', TransactionType::Outgoing)->orderBy('id')->limit(self::RUNS + 1)->pluck('id')->all();
        $newestBatch = $heavy->batches()->orderByDesc('id')->first();
        $today = today()->toDateString();

        $costs = [5.0, 5.25];
        $rows = [
            ['Admin dashboard: summary figures', $this->measure(fn () => $this->send('GET', '/api/dashboard/summary', $admin))],
            ['Inventory list (all 300 items)', $this->measure(fn () => $this->send('GET', '/api/inventory', $admin))],
            ['Issues list (all issues)', $this->measure(fn () => $this->send('GET', '/api/transactions/outgoing', $admin))],
            ['Movement History report (one year)', $this->measure(fn () => $this->send('GET', '/api/reports/movement_history', $admin))],
            ['Record an issue', $this->measure(fn () => $this->send('POST', '/api/transactions/outgoing', $storekeeper, [
                'itemId' => $heavy->id, 'batchId' => $newestBatch->id, 'quantity' => 1, 'date' => $today, 'recipient' => 'Ward 1',
            ]))],
            // The worst case of the recalculation: the oldest receipt of the item with the longest
            // history (216 transactions), so every later transaction is replayed.
            ['Edit the unit cost of an old receipt (216 transactions replayed)', $this->measure(function (int $run) use ($admin, $oldReceipt, $heavy, $costs) {
                return $this->send('PUT', "/api/transactions/{$oldReceipt->id}", $admin, [
                    'type' => 'incoming', 'itemId' => $heavy->id, 'quantity' => $oldReceipt->quantity,
                    'date' => $oldReceipt->date->toDateString(), 'batchNumber' => $oldReceipt->batch->batch_number,
                    'unitCost' => $costs[$run % 2], 'expiryDate' => $oldReceipt->batch->expiry_date?->toDateString(),
                    'supplier' => $oldReceipt->batch->supplier,
                ]);
            })],
            ['Cancel an old issue (216 transactions replayed)', $this->measure(fn (int $run) => $this->send('PATCH', "/api/transactions/{$oldIssues[$run]}/cancel", $admin))],
        ];

        $this->write($rows, $seconds);
    }

    /** Runs $request once to warm up, then RUNS times. @return array{float, float, float} avg, min, max in ms */
    private function measure(callable $request): array
    {
        $request(0)->assertSuccessful();

        $times = [];
        for ($run = 1; $run <= self::RUNS; $run++) {
            $start = hrtime(true);
            $response = $request($run);
            $times[] = (hrtime(true) - $start) / 1e6;
            $response->assertSuccessful();
        }

        return [array_sum($times) / count($times), min($times), max($times)];
    }

    private function send(string $method, string $url, string $token, array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->json($method, $url, $data);
    }

    private function write(array $rows, float $seedSeconds): void
    {
        $lines = [
            '# Response times',
            '',
            sprintf('Run %s on MySQL %s, PHP %s. Data: %d items, %s transactions (built in %.0f s). %d runs per request after one warm-up.',
                now()->toDateTimeString(), DB::scalar('select version()'), PHP_VERSION,
                PerformanceData::ITEMS, number_format(PerformanceData::TRANSACTIONS), $seedSeconds, self::RUNS),
            '',
            '| Request | Average (ms) | Fastest (ms) | Slowest (ms) |',
            '|---|---:|---:|---:|',
        ];
        foreach ($rows as [$name, [$avg, $min, $max]]) {
            $lines[] = sprintf('| %s | %.0f | %.0f | %.0f |', $name, $avg, $min, $max);
        }

        $dir = storage_path('app/performance');
        is_dir($dir) || mkdir($dir, 0777, true);
        file_put_contents("{$dir}/response-times.md", implode("\n", $lines)."\n");
    }
}
