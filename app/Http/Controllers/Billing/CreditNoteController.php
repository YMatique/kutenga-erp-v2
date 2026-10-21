<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\Billing\CreditNote;
use App\Models\Billing\Customer;
use App\Models\Billing\Document;
use App\Models\Billing\DocumentItem;
use App\Models\Billing\DocumentSeries;
use App\Models\Catalog\Product;
use App\Models\Inventory\Warehouse;
use App\Services\Billing\BillingService;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CreditNoteController extends Controller
{
    protected BillingService $billingService;

    public function __construct(BillingService $billingService)
    {
        $this->billingService = $billingService;
    }

    public function index(Request $request): Response
    {
        $companyId = $request->user()->company_id;

        $query = CreditNote::where('company_id', $companyId)
            ->with(['series', 'customer', 'referencedDocument'])
            ->when($request->search, function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    $q->where('document_number', 'like', "%{$search}%")
                        ->orWhere('customer_name', 'like', "%{$search}%")
                        ->orWhere('customer_nuit', 'like', "%{$search}%");
                });
            })
            ->when($request->status, function ($query, $status) {
                if ($status !== 'all') {
                    $query->where('status', $status);
                }
            });

        $kpis = [
            'total_count' => (clone $query)->count(),
            'total_amount' => (clone $query)->sum('grand_total'),
            'paid_amount' => (clone $query)->where('status', 'paid')->sum('grand_total'),
            'pending_amount' => (clone $query)->whereIn('status', ['draft', 'confirmed', 'partial', 'overdue'])->sum('grand_total'),
        ];

        $notes = $query->orderBy('created_at', 'desc')
            ->paginate(15)
            ->withQueryString();

        return Inertia::render('billing/credit-notes/index', [
            'documents' => $notes,
            'filters' => $request->only(['search', 'status']),
            'kpis' => $kpis,
            'type' => 'NC',
            'title' => 'Notas de Crédito',
        ]);
    }

    public function create(Request $request): Response
    {
        $companyId = $request->user()->company_id;

        $customers = Customer::where('company_id', $companyId)->where('is_active', true)->get();
        $products = Product::where('company_id', $companyId)->where('status', 'active')->get();
        $series = DocumentSeries::where('company_id', $companyId)->where('scope', 'billing')->where('is_active', true)->get();
        $warehouses = Warehouse::where('company_id', $companyId)->where('is_active', true)->get();

        // Carregar as faturas válidas para retificação
        $invoices = Document::where('company_id', $companyId)
            ->whereIn('document_type', ['FT', 'FR'])
            ->whereIn('status', ['confirmed', 'paid', 'partial'])
            ->with('items')
            ->get();

        return Inertia::render('billing/credit-notes/create', [
            'customers' => $customers,
            'products' => $products,
            'series' => $series,
            'warehouses' => $warehouses,
            'invoices' => $invoices,
            'returned' => $this->returnedByInvoice($companyId),
            'type' => 'NC',
        ]);
    }

    /**
     * Quanto já foi devolvido de cada produto, por fatura, por notas de crédito emitidas: o formulário
     * mostra com isso o máximo que ainda se pode devolver.
     *
     * @return array<int, array<int, float>> id da fatura => [id do produto => quantidade já devolvida]
     */
    private function returnedByInvoice(int $companyId): array
    {
        return DocumentItem::query()
            ->join('documents', 'documents.id', '=', 'document_items.document_id')
            ->where('documents.company_id', $companyId)
            ->where('documents.document_type', 'NC')
            ->where('documents.returns_stock', true)
            ->whereNotIn('documents.status', ['draft', 'cancelled'])
            ->whereNotNull('documents.referenced_document_id')
            ->whereNotNull('document_items.product_id')
            ->groupBy('documents.referenced_document_id', 'document_items.product_id')
            ->selectRaw('documents.referenced_document_id as invoice_id, document_items.product_id, SUM(document_items.quantity) as qty')
            ->get()
            ->groupBy('invoice_id')
            ->map(fn ($rows) => $rows->mapWithKeys(fn ($row) => [(int) $row->product_id => (float) $row->qty])->all())
            ->all();
    }

    public function store(Request $request)
    {
        $companyId = $request->user()->company_id;

        $validated = $request->validate([
            'referenced_document_id' => ['required', Tenant::exists('documents')],
            'customer_id' => ['nullable', Tenant::exists('customers')],
            'customer_name' => 'required|string|max:255',
            'customer_nuit' => 'required|string|max:15',
            'customer_phone' => 'nullable|string|max:30',
            'customer_email' => 'nullable|email|max:255',
            'customer_address' => 'nullable|string',
            'series_id' => ['nullable', Tenant::exists('document_series')],
            'issue_date' => 'required|date',
            'due_date' => 'required|date|after_or_equal:issue_date',
            'notes' => 'nullable|string',
            // Devolução de mercadoria (repõe stock) ou, por omissão, correção financeira (não mexe no stock)
            'returns_stock' => 'boolean',
            'items' => 'required|array|min:1',
            'items.*.product_id' => ['nullable', Tenant::exists('products')],
            'items.*.product_name' => 'required|string|max:255',
            'items.*.product_sku' => 'nullable|string|max:50',
            'items.*.product_barcode' => 'nullable|string|max:50',
            'items.*.quantity' => 'required|numeric|min:0.001',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.tax_rate' => 'required|numeric|min:0',
            'items.*.discount_percent' => 'nullable|numeric|between:0,100',
        ]);

        $validated['document_type'] = 'NC';

        $document = $this->billingService->createDraft($validated, $companyId);

        return redirect()->route('billing.credit-notes.show', $document->id)
            ->with('success', 'Rascunho de nota de crédito criado com sucesso!');
    }

    public function show(Request $request, $id): Response
    {
        $companyId = $request->user()->company_id;

        $note = CreditNote::where('company_id', $companyId)
            ->with(['items', 'series', 'customer', 'referencedDocument'])
            ->findOrFail($id);

        $warehouses = Warehouse::where('company_id', $companyId)->where('is_active', true)->get();

        return Inertia::render('billing/credit-notes/show', [
            'document' => $note,
            'warehouses' => $warehouses,
            'type' => 'NC',
        ]);
    }

    public function edit(Request $request, $id): Response
    {
        $companyId = $request->user()->company_id;

        $note = CreditNote::where('company_id', $companyId)
            ->with(['items', 'referencedDocument'])
            ->findOrFail($id);

        if ($note->status !== 'draft') {
            abort(403, 'Apenas rascunhos podem ser editados.');
        }

        $customers = Customer::where('company_id', $companyId)->where('is_active', true)->get();
        $products = Product::where('company_id', $companyId)->where('status', 'active')->get();
        $series = DocumentSeries::where('company_id', $companyId)->where('scope', 'billing')->where('is_active', true)->get();
        $warehouses = Warehouse::where('company_id', $companyId)->where('is_active', true)->get();

        // Carregar as faturas válidas para retificação
        $invoices = Document::where('company_id', $companyId)
            ->whereIn('document_type', ['FT', 'FR'])
            ->whereIn('status', ['confirmed', 'paid', 'partial'])
            ->with('items')
            ->get();

        return Inertia::render('billing/credit-notes/edit', [
            'document' => $note,
            'customers' => $customers,
            'products' => $products,
            'series' => $series,
            'warehouses' => $warehouses,
            'invoices' => $invoices,
            'returned' => $this->returnedByInvoice($companyId),
            'type' => 'NC',
        ]);
    }

    public function update(Request $request, $id)
    {
        $companyId = $request->user()->company_id;

        $validated = $request->validate([
            'referenced_document_id' => ['required', Tenant::exists('documents')],
            'customer_id' => ['nullable', Tenant::exists('customers')],
            'customer_name' => 'required|string|max:255',
            'customer_nuit' => 'required|string|max:15',
            'customer_phone' => 'nullable|string|max:30',
            'customer_email' => 'nullable|email|max:255',
            'customer_address' => 'nullable|string',
            'issue_date' => 'required|date',
            'due_date' => 'required|date|after_or_equal:issue_date',
            'notes' => 'nullable|string',
            // Devolução de mercadoria (repõe stock) ou, por omissão, correção financeira (não mexe no stock)
            'returns_stock' => 'boolean',
            'items' => 'required|array|min:1',
            'items.*.product_id' => ['nullable', Tenant::exists('products')],
            'items.*.product_name' => 'required|string|max:255',
            'items.*.product_sku' => 'nullable|string|max:50',
            'items.*.product_barcode' => 'nullable|string|max:50',
            'items.*.quantity' => 'required|numeric|min:0.001',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.tax_rate' => 'required|numeric|min:0',
            'items.*.discount_percent' => 'nullable|numeric|between:0,100',
        ]);

        $this->billingService->updateDraft($id, $validated);

        return redirect()->route('billing.credit-notes.show', $id)
            ->with('success', 'Rascunho de nota de crédito atualizado com sucesso!');
    }

    public function confirm(Request $request, $id)
    {
        $companyId = $request->user()->company_id;
        $note = CreditNote::where('company_id', $companyId)->findOrFail($id);

        // O armazém só é preciso se a nota devolver mercadoria com controlo de stock
        $hasPhysicalProducts = $note->requiresWarehouse();

        $validated = $request->validate([
            'warehouse_id' => $hasPhysicalProducts ? ['required', Tenant::exists('warehouses')] : ['nullable', Tenant::exists('warehouses')],
        ]);

        try {
            $warehouse = null;
            if (! empty($validated['warehouse_id'])) {
                $warehouse = Warehouse::where('company_id', $companyId)->findOrFail($validated['warehouse_id']);
            }
            $this->billingService->confirmAndEmit($note->id, $warehouse);

            return redirect()->back()->with('success', $note->returns_stock
                ? 'Nota de Crédito emitida oficialmente e stock atualizado!'
                : 'Nota de Crédito emitida oficialmente!');
        } catch (\Exception $e) {
            return redirect()->back()->withErrors(['error' => $e->getMessage()]);
        }
    }

    public function cancel(Request $request, $id)
    {
        try {
            $this->billingService->cancel($id);

            return redirect()->back()->with('success', 'Nota de Crédito cancelada com sucesso!');
        } catch (\Exception $e) {
            return redirect()->back()->withErrors(['error' => $e->getMessage()]);
        }
    }
}
