<?php

namespace Tests\Feature\Transactions;

use App\Models\Item;
use App\Models\Transaction;
use App\Models\User;
use App\Policies\TransactionPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Who may edit or cancel a transaction (TransactionPolicy, decision 2): the admin any, at any
 * time; a storekeeper only their own, within 24 hours of recording it.
 */
class TransactionPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private Item $item;

    private User $omar;

    private User $reem;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-13 10:00');
        $this->item = Item::factory()->create();
        $this->omar = User::factory()->create();
        $this->reem = User::factory()->create();
    }

    public function test_a_storekeeper_edits_and_cancels_their_own_transaction_within_24_hours(): void
    {
        $receipt = $this->receive($this->omar);
        $this->travel(23)->hours();
        $this->travel(59)->minutes();

        $this->actingAsStorekeeper($this->omar);
        $this->edit($receipt, ['quantity' => 12])->assertOk();
        $this->cancel($receipt)->assertOk()->assertJsonPath('status', 'cancelled');
    }

    public function test_after_24_hours_a_storekeeper_can_no_longer_change_their_own_transaction(): void
    {
        $receipt = $this->receive($this->omar);
        $this->travel(24)->hours();
        $this->travel(1)->minutes();

        $this->actingAsStorekeeper($this->omar);
        $this->edit($receipt, ['quantity' => 12])->assertForbidden()->assertJsonPath('message', TransactionPolicy::DENIED);
        $this->cancel($receipt)->assertForbidden()->assertJsonPath('message', TransactionPolicy::DENIED);

        $this->assertNothingChanged($receipt);
    }

    public function test_a_storekeeper_cannot_change_a_transaction_someone_else_recorded(): void
    {
        $receipt = $this->receive($this->reem);

        $this->actingAsStorekeeper($this->omar);
        $this->edit($receipt, ['quantity' => 12])->assertForbidden();
        $this->cancel($receipt)->assertForbidden();
        // The permission is checked before the fields: no validation errors are given away.
        $this->edit($receipt, ['quantity' => 'many'])->assertForbidden();

        $this->assertNothingChanged($receipt);
    }

    public function test_the_admin_edits_and_cancels_any_transaction_at_any_time(): void
    {
        $receipt = $this->receive($this->reem);
        $this->travel(90)->days();

        $admin = User::factory()->admin()->create();
        $this->actingAsAdmin($admin);
        $this->edit($receipt, ['quantity' => 12])->assertOk()->assertJsonPath('recordedBy', $this->reem->id);
        $this->cancel($receipt)->assertOk()->assertJsonPath('cancelledBy', $admin->id);
    }

    public function test_viewing_the_history_stays_open_to_every_signed_in_user(): void
    {
        $receipt = $this->receive($this->reem);
        $this->travel(30)->days();

        $this->actingAsStorekeeper($this->omar);
        $this->getJson("/api/transactions/{$receipt->id}/revisions")->assertOk();
    }

    private function receive(User $by): Transaction
    {
        $this->actingAsStorekeeper($by);
        $id = $this->postJson('/api/transactions/incoming', [
            'itemId' => $this->item->id, 'batchNumber' => 'B-1', 'quantity' => 10, 'unitCost' => 5, 'date' => '2026-11-13',
        ])->assertCreated()->json('id');

        return Transaction::findOrFail($id);
    }

    private function edit(Transaction $receipt, array $changes): TestResponse
    {
        return $this->putJson("/api/transactions/{$receipt->id}", [
            'type' => 'incoming', 'itemId' => $this->item->id, 'quantity' => 10, 'date' => '2026-11-13',
            'batchNumber' => 'B-1', 'unitCost' => 5, ...$changes,
        ]);
    }

    private function cancel(Transaction $transaction): TestResponse
    {
        return $this->patchJson("/api/transactions/{$transaction->id}/cancel");
    }

    private function assertNothingChanged(Transaction $receipt): void
    {
        $fresh = $receipt->fresh();
        $this->assertSame(10, $fresh->quantity);
        $this->assertSame('active', $fresh->status->value);
        $this->assertSame(0, $fresh->revisions()->count());
    }
}
