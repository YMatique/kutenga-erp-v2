<?php

namespace Tests\Feature;

use App\Exceptions\BusinessRuleException;
use App\Models\Billing\Customer;
use App\Models\Billing\Document;
use App\Models\Billing\DocumentSeries;
use App\Models\Catalog\Product;
use App\Models\Company;
use App\Models\Inventory\Warehouse;
use App\Models\Role;
use App\Models\User;
use App\Services\Billing\BillingService;
use App\Services\Inventory\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Uma nota de crédito só devolve stock se for uma devolução de mercadoria; uma correção financeira não mexe nele. */
class CreditNoteStockTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private Customer $customer;

    private Warehouse $warehouse;

    private Product $pen;

    private Product $ink;

    private BillingService $billing;

    private StockService $stock;

    private Document $invoice;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create(['name' => 'Empresa', 'nuit' => '123456789', 'address' => 'Maputo', 'phone' => '840000000', 'subscription_plan' => 'empresarial']);
        $this->owner = User::create(['company_id' => $this->company->id, 'name' => 'Dono', 'email' => 'd@x.test', 'password' => bcrypt('password')]);
        $this->owner->assignRole(Role::findOrCreate('owner', 'web'));
        $this->actingAs($this->owner);

        DocumentSeries::create(['company_id' => $this->company->id, 'code' => 'A', 'name' => 'Série', 'year' => (int) date('Y'), 'next_number' => 1, 'is_active' => true, 'created_by' => $this->owner->id]);
        $this->customer = Customer::create(['company_id' => $this->company->id, 'name' => 'Cliente', 'nuit' => '111111111', 'balance' => 0, 'credit_limit' => 999999, 'is_active' => true]);
        $this->warehouse = Warehouse::create(['company_id' => $this->company->id, 'name' => 'Central', 'code' => 'C', 'is_active' => true]);

        $product = fn (string $name) => Product::create([
            'company_id' => $this->company->id, 'name' => $name, 'slug' => strtolower($name), 'sku' => strtoupper($name),
            'price' => 100, 'tax_rate' => 0, 'track_stock' => true, 'status' => 'active',
        ]);
        $this->pen = $product('Caneta');
        $this->ink = $product('Tinta');

        $this->billing = app(BillingService::class);
        $this->stock = app(StockService::class);
        $this->stock->in($this->pen, $this->warehouse, 10);

        // Fatura de 5 canetas: o stock fica em 5
        $this->invoice = $this->emit('FT', [['product' => $this->pen, 'quantity' => 5]], null, $this->warehouse);
    }

    private function qty(Product $product): float
    {
        return (float) DB::table('product_stocks')->where('product_id', $product->id)->where('warehouse_id', $this->warehouse->id)->value('quantity');
    }

    /** Cria o rascunho (ainda sem emitir). */
    private function draft(string $type, array $lines, ?Document $referenced = null, bool $returns = false): Document
    {
        return $this->billing->createDraft([
            'customer_id' => $this->customer->id, 'customer_name' => 'Cliente', 'customer_nuit' => '111111111',
            'document_type' => $type, 'referenced_document_id' => $referenced?->id, 'returns_stock' => $returns,
            'items' => array_map(fn ($line) => [
                'product_id' => $line['product']->id, 'product_name' => $line['product']->name,
                'quantity' => $line['quantity'], 'unit_price' => $line['price'] ?? 100, 'tax_rate' => 0,
            ], $lines),
        ], $this->company->id);
    }

    private function emit(string $type, array $lines, ?Document $referenced = null, ?Warehouse $warehouse = null, bool $returns = false): Document
    {
        return $this->billing->confirmAndEmit($this->draft($type, $lines, $referenced, $returns)->id, $warehouse);
    }

    public function test_a_credit_note_is_a_financial_correction_by_default_and_leaves_the_stock_alone(): void
    {
        $this->assertSame(5.0, $this->qty($this->pen));

        // Sem armazém: uma correção não o pede nem mexe no stock
        $note = $this->emit('NC', [['product' => $this->pen, 'quantity' => 5, 'price' => 10]], $this->invoice);

        $this->assertFalse($note->fresh()->returns_stock);
        $this->assertSame(5.0, $this->qty($this->pen));
        $this->assertSame(0, DB::table('stock_movements')->where('source_type', 'document')->where('source_id', $note->id)->count());
        $this->assertSame(450.0, (float) $this->customer->fresh()->balance); // 500 faturado − 50 corrigido
    }

    public function test_a_return_puts_the_goods_back_and_asks_for_the_warehouse(): void
    {
        $draft = $this->draft('NC', [['product' => $this->pen, 'quantity' => 2]], $this->invoice, returns: true);

        try {
            $this->billing->confirmAndEmit($draft->id); // sem armazém
            $this->fail('Uma devolução de mercadoria exige o armazém.');
        } catch (BusinessRuleException $e) {
            $this->assertStringContainsString('armazém', $e->getMessage());
        }
        $this->assertSame('draft', $draft->fresh()->status);

        $this->billing->confirmAndEmit($draft->id, $this->warehouse);

        $this->assertTrue($draft->fresh()->returns_stock);
        $this->assertSame(7.0, $this->qty($this->pen)); // 5 + 2 devolvidas
    }

    public function test_one_cannot_return_more_than_was_invoiced_taking_earlier_returns_into_account(): void
    {
        $first = $this->emit('NC', [['product' => $this->pen, 'quantity' => 3]], $this->invoice, $this->warehouse, returns: true);

        $second = $this->draft('NC', [['product' => $this->pen, 'quantity' => 3]], $this->invoice, returns: true);

        try {
            $this->billing->confirmAndEmit($second->id, $this->warehouse); // a fatura tem 5, já foram devolvidas 3
            $this->fail('Só faltam 2 por devolver.');
        } catch (BusinessRuleException $e) {
            $this->assertStringContainsString('tem 5', $e->getMessage());
            $this->assertStringContainsString('já foram devolvidos 3', $e->getMessage());
        }

        $this->assertSame(8.0, $this->qty($this->pen)); // só a primeira devolução entrou

        // As 2 que faltam já se podem devolver
        $rest = $this->emit('NC', [['product' => $this->pen, 'quantity' => 2]], $this->invoice, $this->warehouse, returns: true);
        $this->assertSame(10.0, $this->qty($this->pen));

        // Cancelar uma devolução liberta a quantidade para voltar a ser devolvida
        $this->billing->cancel($first->id);
        $this->assertSame(7.0, $this->qty($this->pen));
        $again = $this->emit('NC', [['product' => $this->pen, 'quantity' => 3]], $this->invoice, $this->warehouse, returns: true);
        $this->assertSame(10.0, $this->qty($this->pen));
        $this->assertNotSame($again->id, $rest->id);
    }

    public function test_a_product_that_is_not_on_the_invoice_cannot_be_returned(): void
    {
        $draft = $this->draft('NC', [['product' => $this->ink, 'quantity' => 1]], $this->invoice, returns: true);

        try {
            $this->billing->confirmAndEmit($draft->id, $this->warehouse);
            $this->fail('A tinta não consta da fatura.');
        } catch (BusinessRuleException $e) {
            $this->assertStringContainsString('Tinta não consta da fatura', $e->getMessage());
        }

        $this->assertSame(0.0, $this->qty($this->ink));
    }

    public function test_the_quantity_limit_only_applies_to_returns_not_to_financial_corrections(): void
    {
        // 5 canetas faturadas a 100: uma correção de 1 por caneta, 5 vezes mais do que se "devolveria" em valor, não é uma devolução
        $note = $this->emit('NC', [['product' => $this->pen, 'quantity' => 8, 'price' => 1]], $this->invoice); // 8 × 1 = 8, mais "quantidade" do que a fatura

        $this->assertSame('confirmed', $note->status);
        $this->assertSame(5.0, $this->qty($this->pen));
    }

    public function test_cancelling_a_correction_does_not_touch_the_stock_and_cancelling_a_return_takes_it_out(): void
    {
        $correction = $this->emit('NC', [['product' => $this->pen, 'quantity' => 1, 'price' => 10]], $this->invoice);
        $this->billing->cancel($correction->id);
        $this->assertSame(5.0, $this->qty($this->pen));
        $this->assertSame('cancelled', $correction->fresh()->status);

        $return = $this->emit('NC', [['product' => $this->pen, 'quantity' => 2]], $this->invoice, $this->warehouse, returns: true);
        $this->assertSame(7.0, $this->qty($this->pen));
        $this->billing->cancel($return->id);
        $this->assertSame(5.0, $this->qty($this->pen));
    }

    public function test_the_flag_only_exists_for_credit_notes(): void
    {
        $invoice = $this->draft('FT', [['product' => $this->pen, 'quantity' => 1]], null, returns: true);

        $this->assertFalse($invoice->fresh()->returns_stock);
    }

    public function test_the_form_saves_and_changes_the_choice(): void
    {
        $payload = [
            'referenced_document_id' => $this->invoice->id, 'customer_id' => $this->customer->id,
            'customer_name' => 'Cliente', 'customer_nuit' => '111111111',
            'issue_date' => now()->toDateString(), 'due_date' => now()->toDateString(),
            'items' => [['product_id' => $this->pen->id, 'product_name' => 'Caneta', 'quantity' => 2, 'unit_price' => 100, 'tax_rate' => 0]],
        ];

        $this->post('/billing/credit-notes', $payload)->assertSessionHasNoErrors();
        $note = Document::where('document_type', 'NC')->latest('id')->first();
        $this->assertFalse($note->returns_stock); // por omissão, correção financeira

        $this->put("/billing/credit-notes/{$note->id}", $payload + ['returns_stock' => true])->assertSessionHasNoErrors();
        $this->assertTrue($note->fresh()->returns_stock);

        $this->put("/billing/credit-notes/{$note->id}", $payload + ['returns_stock' => false])->assertSessionHasNoErrors();
        $this->assertFalse($note->fresh()->returns_stock);
    }

    public function test_confirming_through_the_screen_asks_for_the_warehouse_only_for_returns(): void
    {
        $correction = $this->draft('NC', [['product' => $this->pen, 'quantity' => 1, 'price' => 10]], $this->invoice);
        $this->post("/billing/credit-notes/{$correction->id}/confirm")->assertSessionHasNoErrors(); // sem armazém, passa
        $this->assertSame('confirmed', $correction->fresh()->status);

        $return = $this->draft('NC', [['product' => $this->pen, 'quantity' => 1]], $this->invoice, returns: true);
        $this->post("/billing/credit-notes/{$return->id}/confirm")->assertSessionHasErrors('warehouse_id'); // com devolução, é obrigatório
        $this->post("/billing/credit-notes/{$return->id}/confirm", ['warehouse_id' => $this->warehouse->id])->assertSessionHasNoErrors();
        $this->assertSame(6.0, $this->qty($this->pen));
    }

    public function test_the_form_is_told_how_much_was_already_returned_of_each_product(): void
    {
        $this->emit('NC', [['product' => $this->pen, 'quantity' => 3]], $this->invoice, $this->warehouse, returns: true);
        $this->emit('NC', [['product' => $this->pen, 'quantity' => 1, 'price' => 10]], $this->invoice); // correção: não conta
        $this->draft('NC', [['product' => $this->pen, 'quantity' => 1]], $this->invoice, returns: true); // rascunho: não conta

        $this->get('/billing/credit-notes/create')->assertInertia(fn (Assert $page) => $page
            ->where('returned.'.$this->invoice->id.'.'.$this->pen->id, 3)
        );
    }
}
