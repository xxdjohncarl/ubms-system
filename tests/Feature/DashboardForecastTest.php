<?php

namespace Tests\Feature;

use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SystemSetting;
use App\Models\Unit;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DashboardForecastTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_dashboard_projects_sales_and_stockouts_from_recent_connected_activity(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(12));
        $administrator = $this->userWithDashboardPermission();
        $this->createSale($administrator, 'FORECAST-001', 100, now()->subDays(27)->setTime(12, 0));
        $this->createSale($administrator, 'FORECAST-002', 200, now()->subDays(14)->setTime(12, 0));
        $this->createSale($administrator, 'FORECAST-003', 300, now()->subDay()->setTime(12, 0));
        $this->createSale($administrator, 'FORECAST-TODAY', 5000, now());
        $this->createSale($administrator, 'FORECAST-CANCELLED', 9000, now()->subDays(10), 'cancelled');

        $product = Product::query()->create([
            'unit_id' => Unit::query()->where('abbreviation', 'pc')->value('id'),
            'sku' => 'FORECAST-STOCK-001',
            'name' => 'Forecast stock item',
            'purchase_price' => 50,
            'selling_price' => 100,
            'stock_on_hand' => 10,
            'reorder_level' => 2,
            'tracks_inventory' => true,
            'is_active' => true,
        ]);
        $this->createMovement($product, 'sale', -7, now()->subDays(14));
        $this->createMovement($product, 'service_part', -7, now()->subDays(7));
        $this->createMovement($product, 'sale', -28, now()->subDays(29));
        $this->createMovement($product, 'sale', 100, now()->subDays(3));

        $this->actingAs($administrator)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Predictive statistics')
            ->assertSee('Sales forecast unavailable')
            ->assertSee('3 active sales days are currently recorded.')
            ->assertSee('Insufficient usage history')
            ->assertSee('Projected stockouts')
            ->assertDontSee($product->sku)
            ->assertDontSee('No near-term stockouts predicted');
    }

    public function test_dashboard_explains_when_sales_forecast_has_no_history(): void
    {
        $this->actingAs($this->userWithDashboardPermission())->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Sales forecast unavailable')
            ->assertSee('0 active sales days are currently recorded.')
            ->assertSee('Insufficient usage history')
            ->assertDontSee('Projected sales next 7 days');
    }

    public function test_dashboard_does_not_forecast_from_one_active_sales_day(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(12));
        $administrator = $this->userWithDashboardPermission();
        $this->createSale($administrator, 'ONE-ACTIVE-DAY', 1000, now()->subDay()->setTime(12, 0));

        $this->actingAs($administrator)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Sales forecast unavailable')
            ->assertSee('1 active sales day is currently recorded.')
            ->assertDontSee('Estimated sales next 7 days');
    }

    public function test_dashboard_requires_seven_active_days_and_uses_the_best_validated_forecast_method(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(12));
        $administrator = $this->userWithDashboardPermission();

        for ($dayOffset = 0; $dayOffset < 84; $dayOffset++) {
            $date = now()->subDays(84 - $dayOffset)->setTime(12, 0);
            $weeklySales = (intdiv($dayOffset, 7) + 1) * 10;

            $this->createSale($administrator, 'BACKTEST-'.str_pad((string) $dayOffset, 3, '0', STR_PAD_LEFT), $weeklySales, $date);
        }

        $this->actingAs($administrator)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('₱840.00')
            ->assertSee('28 active sales days')
            ->assertSee('Method: Previous-week baseline')
            ->assertSee('Chronological 7-day backtest (8 windows)')
            ->assertSee('Previous-week baseline — MAE')
            ->assertSee('MAPE');
    }

    public function test_dashboard_does_not_predict_stockouts_without_three_distinct_usage_days(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(12));
        $administrator = $this->userWithDashboardPermission();
        $product = $this->createTrackedProduct('INSUFFICIENT-HISTORY');
        $this->createMovement($product, 'sale', -2, now()->subDays(14));
        $this->createMovement($product, 'service_part', -2, now()->subDays(7));

        $this->actingAs($administrator)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Insufficient usage history')
            ->assertSee('At least 3 distinct usage days per tracked item')
            ->assertDontSee($product->sku)
            ->assertDontSee('No near-term stockouts predicted');
    }

    public function test_dashboard_reports_no_predicted_stockouts_when_history_is_sufficient_and_stock_is_high(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(12));
        $administrator = $this->userWithDashboardPermission();
        $product = $this->createTrackedProduct('SUFFICIENT-HISTORY');
        $this->createMovement($product, 'sale', -1, now()->subDays(14));
        $this->createMovement($product, 'sale', -1, now()->subDays(7));
        $this->createMovement($product, 'service_part', -1, now()->subDay());

        $this->actingAs($administrator)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('No near-term stockouts predicted')
            ->assertSee('Items with fewer than 3 usage days are not assessed.')
            ->assertDontSee('Insufficient usage history');
    }

    public function test_dashboard_labels_active_employee_supporting_text_correctly(): void
    {
        $this->actingAs($this->userWithDashboardPermission())->get(route('dashboard'))
            ->assertOk()
            ->assertSee('On the active employee roster')
            ->assertDontSee('registered customers');
    }

    public function test_dashboard_query_count_stays_constant_as_inventory_grows(): void
    {
        $administrator = $this->userWithDashboardPermission();
        Cache::store('file')->forget('system-settings.company-profile');
        SystemSetting::companyProfile();

        $this->actingAs($administrator)->get(route('dashboard'))->assertOk();
        $connection = DB::connection();
        $connection->enableQueryLog();
        $connection->flushQueryLog();
        $this->actingAs($administrator)->get(route('dashboard'))->assertOk();
        $smallCatalogQueryCount = count($connection->getQueryLog());

        $unitId = Unit::query()->where('abbreviation', 'pc')->value('id');
        for ($index = 1; $index <= 20; $index++) {
            Product::query()->create([
                'unit_id' => $unitId,
                'sku' => 'QUERY-COUNT-'.$index,
                'name' => 'Query count item '.$index,
                'purchase_price' => 50,
                'selling_price' => 100,
                'stock_on_hand' => 1,
                'reorder_level' => 2,
                'tracks_inventory' => true,
                'is_active' => true,
            ]);
        }

        $connection->flushQueryLog();
        $this->actingAs($administrator)->get(route('dashboard'))->assertOk();

        $this->assertSame($smallCatalogQueryCount, count($connection->getQueryLog()));
    }

    private function userWithDashboardPermission(): User
    {
        $role = Role::query()->where('name', 'administrator')->firstOrFail();
        $user = User::factory()->create();
        $user->roles()->attach($role);

        return $user;
    }

    private function createSale(
        User $cashier,
        string $saleNumber,
        float $total,
        DateTimeInterface $completedAt,
        string $status = 'completed',
    ): Sale {
        return Sale::query()->create([
            'sale_number' => $saleNumber,
            'cashier_id' => $cashier->id,
            'status' => $status,
            'subtotal' => $total,
            'total' => $total,
            'payment_status' => 'paid',
            'completed_at' => $completedAt,
        ]);
    }

    private function createMovement(
        Product $product,
        string $movementType,
        float $quantity,
        DateTimeInterface $createdAt,
    ): void {
        $movement = InventoryMovement::query()->create([
            'product_id' => $product->id,
            'movement_type' => $movementType,
            'quantity' => $quantity,
            'unit_cost' => 50,
        ]);
        $movement->created_at = $createdAt;
        $movement->save();
    }

    private function createTrackedProduct(string $sku): Product
    {
        return Product::query()->create([
            'unit_id' => Unit::query()->where('abbreviation', 'pc')->value('id'),
            'sku' => $sku,
            'name' => 'Forecast stock item '.$sku,
            'purchase_price' => 50,
            'selling_price' => 100,
            'stock_on_hand' => 1000,
            'reorder_level' => 2,
            'tracks_inventory' => true,
            'is_active' => true,
        ]);
    }
}
