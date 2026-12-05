<?php

namespace Tests\Performance;

use App\Models\Category;
use App\Models\Item;
use App\Models\Transaction;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\TransactionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Fills the database with a year of activity for the performance tests:
 *
 *   300 items in 6 categories, 4 users (1 admin, 3 storekeepers), 5,000 transactions:
 *   - 299 items x 16 transactions (4 receipts, 12 issues)        = 4,784
 *   - 1 "heavy" item x 216 transactions (24 receipts, 192 issues) =   216
 *
 * Every transaction goes through TransactionService, as the API records it, at the moment it
 * "happened" (Carbon::setTestNow), so stock, Average Cost and alerts are real. Random figures use
 * a fixed seed, so every run builds the same data.
 */
class PerformanceData
{
    public const ITEMS = 300;

    public const TRANSACTIONS = 5000;

    public User $admin;

    public User $storekeeper;

    public Item $heavy;

    /** @var array<int, User> */
    private array $storekeepers = [];

    public function __construct(private readonly TransactionService $transactions) {}

    public function build(): void
    {
        mt_srand(42);
        $today = today();

        try {
            DB::transaction(function () use ($today) {
                $this->admin = User::factory()->admin()->create(['email' => 'perf-admin@test.ps']);
                $this->storekeepers = User::factory()->count(3)->create()->all();
                $this->storekeeper = $this->storekeepers[0];

                $categories = Category::factory()->count(6)->create();
                for ($n = 1; $n <= self::ITEMS; $n++) {
                    $item = Item::factory()->create([
                        'name' => sprintf('Item %03d', $n),
                        'category_id' => $categories[$n % 6]->id,
                        'min_qty' => 20,
                    ]);
                    $n === 1
                        ? $this->history($this->heavy = $item, $today, receipts: 24, issuesEach: 8, every: 15, receiptQty: 500)
                        : $this->history($item, $today, receipts: 4, issuesEach: 3, every: 90, receiptQty: 200);
                }
            });
        } finally {
            Carbon::setTestNow();
        }

        app(NotificationService::class)->syncAll();
    }

    /** Receipts $every days apart over the past year; after each, $issuesEach issues from its batch. */
    private function history(Item $item, Carbon $today, int $receipts, int $issuesEach, int $every, int $receiptQty): void
    {
        for ($r = 0; $r < $receipts; $r++) {
            $day = $today->copy()->subDays(360 - $r * $every);
            $receipt = $this->at($day, 9, fn () => $this->transactions->recordIncoming([
                'itemId' => $item->id,
                'batchNumber' => "B-{$item->id}-{$r}",
                'quantity' => $receiptQty,
                'unitCost' => mt_rand(100, 5000) / 100,
                'date' => $day->toDateString(),
                'expiryDate' => $day->copy()->addYears(2)->toDateString(),
                'supplier' => 'MedSupply',
            ], $this->storekeepers[mt_rand(0, 2)]));

            for ($i = 1; $i <= $issuesEach; $i++) {
                $issueDay = $day->copy()->addDays(intdiv($every * $i, $issuesEach + 1));
                $this->at($issueDay, 13, fn () => $this->transactions->recordIssue([
                    'itemId' => $item->id,
                    'batchId' => $receipt->batch_id,
                    'quantity' => mt_rand(5, 20),
                    'date' => $issueDay->toDateString(),
                    'recipient' => 'Ward '.mt_rand(1, 8),
                ], $this->storekeepers[mt_rand(0, 2)]));
            }
        }
    }

    private function at(Carbon $day, int $hour, callable $record): Transaction
    {
        Carbon::setTestNow($day->copy()->setTime($hour, mt_rand(0, 59)));

        return $record();
    }
}
