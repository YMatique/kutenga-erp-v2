<?php

namespace Tests\Feature;

use App\Models\Catalog\Product;
use App\Models\Company;
use App\Models\Inventory\StockTransfer;
use App\Models\Inventory\Warehouse;
use App\Models\SystemNotification;
use App\Models\User;
use App\Services\Inventory\StockService;
use App\Services\Inventory\StockTransferService;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** Avisos das transferências em trânsito: recebidas em parte e as que ficam esquecidas a caminho. */
class TransferTransitAlertsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Warehouse $origin;

    private Warehouse $destination;

    private Product $pen;

    private StockService $stock;

    private StockTransferService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-20 12:00:00');
        config(['inventory.transit_alert_days' => 3]);

        $this->company = Company::create(['name' => 'Empresa', 'nuit' => '123456789', 'address' => 'Maputo', 'phone' => '840000000']);
        $this->origin = Warehouse::create(['company_id' => $this->company->id, 'name' => 'Maputo', 'code' => 'MP', 'is_active' => true]);
        $this->destination = Warehouse::create(['company_id' => $this->company->id, 'name' => 'Beira', 'code' => 'BR', 'is_active' => true]);

        foreach (['inventory.view', 'inventory.transfer', 'inventory.receive'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $user = User::create(['company_id' => $this->company->id, 'name' => 'Operador', 'email' => 'o@x.test', 'password' => bcrypt('password')]);
        $user->givePermissionTo(['inventory.view', 'inventory.transfer', 'inventory.receive']);
        $this->actingAs($user);

        $this->pen = $this->product('Caneta', $this->company);
        $this->stock = app(StockService::class);
        $this->service = app(StockTransferService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function product(string $name, Company $company): Product
    {
        return Product::create([
            'company_id' => $company->id, 'name' => $name, 'slug' => strtolower($name).'-'.$company->id, 'sku' => strtoupper($name).$company->id,
            'price' => 10, 'cost' => 10, 'track_stock' => true, 'status' => 'active',
        ]);
    }

    /** Uma transferência de 10 canetas já enviada há `$daysAgo` dias. */
    private function shipped(int $daysAgo = 0): StockTransfer
    {
        $this->stock->in($this->pen, $this->origin, 10);

        $transfer = StockTransfer::create([
            'company_id' => $this->company->id, 'from_warehouse_id' => $this->origin->id,
            'to_warehouse_id' => $this->destination->id, 'status' => 'approved',
        ]);
        $transfer->items()->create(['product_id' => $this->pen->id, 'quantity' => 10]);
        $this->service->ship($transfer);
        $transfer->forceFill(['shipped_at' => now()->subDays($daysAgo)])->save();

        return $transfer;
    }

    private function notifications(string $type, ?bool $read = null)
    {
        return SystemNotification::where('type', $type)->when($read !== null, fn ($q) => $q->where('is_read', $read))->get();
    }

    // ── Receção parcial ─────────────────────────────────────────────────────

    public function test_a_partial_receipt_raises_one_warning_that_the_next_one_replaces(): void
    {
        $transfer = $this->shipped();
        $item = $transfer->items->first();

        $this->service->receive($transfer, [$item->id => 4], [$item->id => 'pending']);

        $warning = $this->notifications('transfer_partial', false)->sole();
        $this->assertStringContainsString('Caneta: faltam 6', $warning->message);
        $this->assertSame("/inventory/transfers/{$transfer->id}", $warning->link);

        $this->service->receive($transfer, [$item->id => 3], [$item->id => 'pending']);

        $this->assertCount(1, $this->notifications('transfer_partial', false)); // um só por ler
        $this->assertStringContainsString('Caneta: faltam 3', $this->notifications('transfer_partial', false)->sole()->message);
        $this->assertCount(2, $this->notifications('transfer_partial')); // o anterior ficou lido, não apagado
    }

    public function test_finishing_or_cancelling_a_transfer_resolves_its_warnings(): void
    {
        $partial = $this->shipped();
        $item = $partial->items->first();
        $this->service->receive($partial, [$item->id => 4], [$item->id => 'pending']);
        $this->artisan('app:check-transfers-in-transit'); // sem atraso: não cria nada
        $partial->forceFill(['shipped_at' => now()->subDays(5)])->save();
        $this->artisan('app:check-transfers-in-transit');

        $this->assertCount(1, $this->notifications('transfer_partial', false));
        $this->assertCount(1, $this->notifications('transfer_overdue', false));

        $this->service->receive($partial, [$item->id => 6]); // chega o resto

        $this->assertCount(0, $this->notifications('transfer_partial', false));
        $this->assertCount(0, $this->notifications('transfer_overdue', false));

        // Cancelar uma esquecida em trânsito também resolve o aviso dela
        $forgotten = $this->shipped(5);
        $this->artisan('app:check-transfers-in-transit');
        $this->assertCount(1, $this->notifications('transfer_overdue', false));

        $this->service->cancel($forgotten);

        $this->assertCount(0, $this->notifications('transfer_overdue', false));
    }

    // ── Transferências esquecidas em trânsito ───────────────────────────────

    public function test_the_command_warns_about_transfers_in_transit_for_too_long_only(): void
    {
        $late = $this->shipped(5);
        $this->shipped(1); // recente
        $done = $this->shipped(9);
        $this->service->receive($done); // já recebida: não se avisa

        $this->artisan('app:check-transfers-in-transit')->assertSuccessful();

        $warning = $this->notifications('transfer_overdue')->sole();
        $this->assertSame("/inventory/transfers/{$late->id}", $warning->link);
        $this->assertSame($this->company->id, $warning->company_id);
        $this->assertFalse($warning->is_read);
        $this->assertStringContainsString('há 5 dias', $warning->message);
        $this->assertStringContainsString('Maputo para Beira', $warning->message);
    }

    public function test_the_warning_is_not_repeated_every_day_but_comes_back_after_the_limit(): void
    {
        $this->shipped(4);

        $this->artisan('app:check-transfers-in-transit');
        $this->artisan('app:check-transfers-in-transit'); // no mesmo dia
        Carbon::setTestNow(now()->addDays(2));
        $this->artisan('app:check-transfers-in-transit'); // dois dias depois: ainda dentro do intervalo

        $this->assertCount(1, $this->notifications('transfer_overdue'));

        // Lido ou não, volta a avisar passado o intervalo se continuar em trânsito
        $this->notifications('transfer_overdue')->each->update(['is_read' => true]);
        Carbon::setTestNow(now()->addDays(2));
        $this->artisan('app:check-transfers-in-transit');

        $this->assertCount(2, $this->notifications('transfer_overdue'));
        $this->assertCount(1, $this->notifications('transfer_overdue', false));
    }

    public function test_each_company_is_warned_about_its_own_transfers(): void
    {
        $this->shipped(5);

        $other = Company::create(['name' => 'Outra', 'nuit' => '999999999', 'address' => 'Beira', 'phone' => '820000000']);
        $from = Warehouse::create(['company_id' => $other->id, 'name' => 'Deles A', 'code' => 'A', 'is_active' => true]);
        $to = Warehouse::create(['company_id' => $other->id, 'name' => 'Deles B', 'code' => 'B', 'is_active' => true]);
        $foreign = StockTransfer::create(['company_id' => $other->id, 'from_warehouse_id' => $from->id, 'to_warehouse_id' => $to->id, 'status' => 'in_transit', 'shipped_at' => now()->subDays(8)]);

        $this->artisan('app:check-transfers-in-transit');

        $this->assertSame([$this->company->id, $other->id], $this->notifications('transfer_overdue')->pluck('company_id')->sort()->values()->all());
        $this->assertSame("/inventory/transfers/{$foreign->id}", $this->notifications('transfer_overdue')->firstWhere('company_id', $other->id)->link);
    }

    public function test_the_limit_comes_from_the_configuration_and_the_command_is_scheduled(): void
    {
        $this->shipped(5);
        config(['inventory.transit_alert_days' => 7]);

        $this->artisan('app:check-transfers-in-transit')->assertSuccessful();
        $this->assertCount(0, $this->notifications('transfer_overdue')); // 5 dias ainda não chega

        $scheduled = collect(app(Schedule::class)->events())->contains(fn ($event) => str_contains($event->command, 'app:check-transfers-in-transit'));
        $this->assertTrue($scheduled);
    }

    // ── Dashboard e ecrãs ───────────────────────────────────────────────────

    public function test_the_dashboard_counts_the_delayed_transfers_and_follows_the_warehouse_filter(): void
    {
        $this->shipped(5);
        $this->shipped(5);
        $this->shipped(1);

        $third = Warehouse::create(['company_id' => $this->company->id, 'name' => 'Nampula', 'code' => 'NP', 'is_active' => true]);

        $this->get('/inventory')->assertInertia(fn (Assert $page) => $page
            ->where('queue.transfers_in_transit', 3)
            ->where('queue.transfers_delayed', 2)
            ->where('queue.transit_alert_days', 3)
        );

        $this->get("/inventory?warehouse_id={$this->destination->id}")->assertInertia(fn (Assert $page) => $page->where('queue.transfers_delayed', 2));
        $this->get("/inventory?warehouse_id={$third->id}")->assertInertia(fn (Assert $page) => $page->where('queue.transfers_delayed', 0));
    }

    public function test_the_transfer_screens_carry_the_limit_in_days(): void
    {
        $transfer = $this->shipped(5);

        $this->get('/inventory/transfers')->assertInertia(fn (Assert $page) => $page
            ->where('transit_alert_days', 3)
            ->where('transfers.data.0.days_in_transit', 5)
        );
        $this->get("/inventory/transfers/{$transfer->id}")->assertInertia(fn (Assert $page) => $page
            ->where('transit_alert_days', 3)
            ->where('transfer.days_in_transit', 5)
        );

        // Só conta enquanto segue em trânsito
        $this->service->receive($transfer);
        $this->get("/inventory/transfers/{$transfer->id}")->assertInertia(fn (Assert $page) => $page->where('transfer.days_in_transit', null));
    }

    // ── Receber tudo, a partir da lista ─────────────────────────────────────

    public function test_receiving_without_quantities_receives_everything_that_is_missing(): void
    {
        $transfer = $this->shipped(1);
        $item = $transfer->items->first();
        $this->service->receive($transfer, [$item->id => 4], [$item->id => 'pending']);

        // É o pedido da ação "Receber tudo" da lista: sem quantidades nem destinos
        $this->post("/inventory/transfers/{$transfer->id}/receive")->assertSessionHas('success');

        $this->assertSame('completed', $transfer->fresh()->status);
        $this->assertEquals(10, $item->fresh()->received_quantity);
        $this->assertSame(10.0, (float) DB::table('product_stocks')->where('product_id', $this->pen->id)->where('warehouse_id', $this->destination->id)->value('quantity'));
    }
}
