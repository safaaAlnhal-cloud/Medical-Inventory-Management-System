<?php

namespace Tests\Feature\Security;

use App\Models\Category;
use App\Models\Item;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Security checks across the whole API (the per-feature tests cover single routes):
 * every route needs a token, every admin-only route refuses a storekeeper, search text is never
 * run as SQL, and fields the client must not set are ignored.
 */
class SecurityTest extends TestCase
{
    use RefreshDatabase;

    /** The admin-only routes. A route added or removed here is a permission change: review it. */
    private const ADMIN_ONLY = [
        'DELETE api/categories/{category}',
        'GET api/dashboard/stock-movement',
        'GET api/users',
        'POST api/categories',
        'POST api/users',
        'PUT api/categories/{category}',
        'PUT api/profile',
        'PUT api/users/{user}',
        'PUT api/users/{user}/password',
    ];

    private const INJECTIONS = [
        "' OR 1=1 --",
        "' OR '1'='1",
        '" OR ""="',
        "'; DROP TABLE items; --",
        "1' UNION SELECT email, password FROM users --",
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-13 10:00');
    }

    public function test_every_api_route_except_sign_in_refuses_a_request_without_a_token(): void
    {
        $checked = 0;
        foreach ($this->apiRoutes() as [$method, $route]) {
            if ($route->uri() === 'api/auth/login') {
                continue;
            }
            $this->json($method, $this->url($route, []))->assertUnauthorized();
            $checked++;
        }

        $this->assertSame(47, $checked, 'Every protected route was checked.');
    }

    public function test_a_storekeeper_gets_403_on_every_admin_only_route(): void
    {
        $ids = ['category' => Category::factory()->create()->id, 'user' => User::factory()->create()->id];

        $adminOnly = [];
        foreach ($this->apiRoutes() as [$method, $route]) {
            if (in_array('role:admin', $route->gatherMiddleware(), true)) {
                $adminOnly[] = "{$method} {$route->uri()}";
                $this->actingAsStorekeeper()->json($method, $this->url($route, $ids))->assertForbidden();
            }
        }

        sort($adminOnly);
        $this->assertSame(self::ADMIN_ONLY, $adminOnly);
    }

    public function test_search_text_is_never_run_as_sql(): void
    {
        $item = Item::factory()->create(['name' => 'Paracetamol 500mg']);
        $this->receive($item);
        $admin = User::factory()->admin()->create(['email' => 'admin@test.ps']);
        $counts = $this->tableCounts();

        // Control: an ordinary search does find the data, so an empty result below means something.
        $this->actingAsAdmin($admin)->getJson('/api/inventory?search=parac')->assertOk()->assertSee('Paracetamol');
        $this->getJson('/api/users?search=admin')->assertOk()->assertSee('admin@test.ps');

        foreach (self::INJECTIONS as $text) {
            $search = ['search' => $text];
            foreach (['/api/inventory', '/api/transactions/incoming', '/api/users', '/api/reports/movement_history'] as $url) {
                $this->actingAsAdmin($admin)->getJson($url.'?'.http_build_query($search))
                    ->assertOk()
                    ->assertDontSee('Paracetamol')
                    ->assertDontSee('admin@test.ps');
            }
        }

        $this->assertTrue(Schema::hasTable('items'));
        $this->assertSame($counts, $this->tableCounts(), 'No row was added, changed away or deleted.');
    }

    public function test_a_new_transaction_ignores_fields_the_client_must_not_set(): void
    {
        $item = Item::factory()->create();
        $storekeeper = User::factory()->create();
        $other = User::factory()->create();
        $forbidden = [
            'recorded_by' => $other->id, 'recordedBy' => $other->id,
            'status' => 'cancelled', 'cancelled_at' => '2026-11-12 10:00', 'cancelled_by' => $other->id,
        ];

        $incoming = $this->actingAsStorekeeper($storekeeper)->postJson('/api/transactions/incoming', [
            'itemId' => $item->id, 'batchNumber' => 'B-1', 'quantity' => 10, 'unitCost' => 5, 'date' => '2026-11-10',
            ...$forbidden,
        ])->assertCreated();

        // An issue's cost is the item's Average Cost at that moment, never a figure the client sends.
        $issue = $this->postJson('/api/transactions/outgoing', [
            'itemId' => $item->id, 'batchId' => $incoming->json('batchId'), 'quantity' => 2,
            'date' => '2026-11-11', 'recipient' => 'Ward A', 'unitCost' => 0.01, 'unit_cost' => 0.01,
            ...$forbidden,
        ])->assertCreated();

        foreach ([$incoming->json('id'), $issue->json('id')] as $id) {
            $transaction = Transaction::findOrFail($id);
            $this->assertSame($storekeeper->id, $transaction->recorded_by);
            $this->assertSame('active', $transaction->status->value);
            $this->assertNull($transaction->cancelled_at);
            $this->assertNull($transaction->cancelled_by);
        }
        $this->assertEquals(5, Transaction::findOrFail($issue->json('id'))->unit_cost);
    }

    public function test_an_item_edit_cannot_change_its_stock_or_average_cost(): void
    {
        $item = Item::factory()->create(['name' => 'Gloves']);
        $this->receive($item);
        $before = $item->fresh()->only(['avg_unit_cost']);
        $quantity = $item->batches()->sum('quantity');

        $this->actingAsAdmin()->putJson("/api/inventory/{$item->id}", [
            'name' => 'Gloves', 'categoryId' => $item->category_id, 'unit' => 'box', 'minQty' => 5,
            'avg_unit_cost' => 999, 'avgUnitCost' => 999, 'quantity' => 999, 'stock' => 999,
        ])->assertOk();

        $this->assertSame($before, $item->fresh()->only(['avg_unit_cost']));
        $this->assertEquals($quantity, $item->batches()->sum('quantity'));
    }

    public function test_editing_or_cancelling_a_transaction_that_does_not_exist_is_a_clean_404(): void
    {
        $this->actingAsAdmin();

        foreach (['999999', 'abc', '1;DROP TABLE transactions'] as $id) {
            $this->putJson("/api/transactions/{$id}", ['quantity' => 1])->assertNotFound()->assertJsonMissingPath('trace');
            $this->patchJson("/api/transactions/{$id}/cancel")->assertNotFound()->assertJsonMissingPath('trace');
        }
    }

    /** @return list<array{string, RouteDefinition}> one entry per API method and route (HEAD left out) */
    private function apiRoutes(): array
    {
        $routes = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/')) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $routes[] = [$method, $route];
            }
        }

        return $routes;
    }

    /** The route's URL with a valid value in each parameter. */
    private function url(RouteDefinition $route, array $ids): string
    {
        $values = ['type' => 'movement_history', 'key' => 'low_stock-1', 'code' => 'X1', ...$ids];

        return '/'.preg_replace_callback('/\{(\w+)\??}/', fn ($m) => (string) ($values[$m[1]] ?? 1), $route->uri());
    }

    private function receive(Item $item): void
    {
        $this->actingAsStorekeeper()->postJson('/api/transactions/incoming', [
            'itemId' => $item->id, 'batchNumber' => 'B-'.$item->id, 'quantity' => 10, 'unitCost' => 5, 'date' => '2026-11-10',
        ])->assertCreated();
    }

    /** @return array<string, int> */
    private function tableCounts(): array
    {
        return collect(['users', 'items', 'batches', 'transactions', 'categories'])
            ->mapWithKeys(fn ($table) => [$table => DB::table($table)->count()])->all();
    }
}
