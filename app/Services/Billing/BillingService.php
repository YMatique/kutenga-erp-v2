<?php

namespace App\Services\Billing;

use App\Exceptions\BusinessRuleException;
use App\Models\Billing\Customer;
use App\Models\Billing\Document;
use App\Models\Billing\DocumentItem;
use App\Models\Billing\DocumentSeries;
use App\Models\Billing\Payment;
use App\Models\Billing\PaymentAllocation;
use App\Models\Catalog\Product;
use App\Models\Company;
use App\Models\Inventory\StockMovement;
use App\Models\Inventory\Warehouse;
use App\Models\SystemNotification;
use App\Services\Inventory\StockService;
use App\Support\BusinessTime;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class BillingService
{
    /** Tipos de documento cujos itens não são repreçados a partir do catálogo. */
    private const FREE_PRICING_TYPES = ['NC', 'ND', 'RC'];

    protected StockService $stockService;

    /** O dia de hoje no fuso do negócio (a aplicação corre em UTC e à noite já seria "amanhã"). */
    private function businessToday(): string
    {
        return BusinessTime::date();
    }

    /**
     * Injeção de dependência do StockService existente para baixa automática.
     */
    public function __construct(StockService $stockService)
    {
        $this->stockService = $stockService;
    }

    /**
     * Criação de um Rascunho Documental (Draft).
     */
    public function createDraft(array $payload, int $companyId): Document
    {
        return DB::transaction(function () use ($payload, $companyId) {

            $seriesId = $payload['series_id'] ?? null;
            if (! $seriesId) {
                $series = DocumentSeries::where('company_id', $companyId)
                    ->where('scope', 'billing')
                    ->where('year', date('Y'))
                    ->where('is_active', true)
                    ->first();

                if (! $series) {
                    throw new BusinessRuleException('Nenhuma série documental ativa configurada para o ano atual.');
                }
                $seriesId = $series->id;
            }

            // Cria o documento em modo rascunho
            $document = Document::create([
                'company_id' => $companyId,
                'branch_id' => $payload['branch_id'] ?? null,
                'series_id' => $seriesId,
                'customer_id' => $payload['customer_id'] ?? null,

                // Persistência Histórica do Cliente (Snapshot imutável)
                'customer_name' => $payload['customer_name'] ?? 'Consumidor Final',
                'customer_nuit' => $payload['customer_nuit'] ?? '999999999',
                'customer_phone' => $payload['customer_phone'] ?? null,
                'customer_email' => $payload['customer_email'] ?? null,
                'customer_address' => $payload['customer_address'] ?? 'Maputo, Moçambique',

                'document_type' => $payload['document_type'] ?? 'FR',
                'source_module' => $payload['source_module'] ?? 'billing',
                'status' => 'draft',
                'issue_date' => $payload['issue_date'] ?? $this->businessToday(),
                'due_date' => $payload['due_date'] ?? $this->businessToday(),
                'notes' => $payload['notes'] ?? null,
                'referenced_document_id' => $payload['referenced_document_id'] ?? null,
                // Só as notas de crédito escolhem se devolvem mercadoria; por omissão é uma correção financeira
                'returns_stock' => ($payload['document_type'] ?? null) === 'NC' && ! empty($payload['returns_stock']),
                'created_by' => Auth::id(),
            ]);

            // Insere os itens calculando as taxas individuais
            if (! empty($payload['items'])) {
                foreach ($payload['items'] as $item) {
                    $this->addItem($document, $item);
                }
            }

            $this->recalculateTotals($document);

            return $document->load('items');
        });
    }

    /**
     * Adiciona um item ao rascunho calculando as regras do IVA (16% Moçambique).
     */
    public function addItem(Document $document, array $itemData): DocumentItem
    {
        if ($document->status !== 'draft') {
            throw new BusinessRuleException('Imutabilidade: Não é permitido modificar itens de um documento já emitido.');
        }

        $qty = floatval($itemData['quantity']);
        $price = floatval($itemData['unit_price']);
        $discountPercent = floatval($itemData['discount_percent'] ?? 0.00);
        $taxRate = floatval($itemData['tax_rate'] ?? 16.00); // IVA padrão de 16%

        // Itens de catálogo: nome, preço e IVA vêm sempre do produto, nunca do pedido.
        // (Um cliente HTTP forjado poderia vender a 0,01 ou sem IVA.) Itens livres, sem produto,
        // mantêm os valores enviados; notas de crédito/débito e recibos refletem o documento original.
        if (! empty($itemData['product_id']) && ! in_array($document->document_type, self::FREE_PRICING_TYPES, true)) {
            $product = Product::where('company_id', $document->company_id)->find($itemData['product_id']);

            if (! $product) {
                throw new BusinessRuleException('Produto inválido ou de outra empresa.');
            }

            $itemData['product_name'] = $product->name;
            $itemData['product_sku'] = $product->sku;
            $itemData['product_barcode'] = $product->barcode;
            $price = (float) $product->price;
            $taxRate = $product->tax_is_exempt ? 0.0 : (float) ($product->tax_rate ?? 16.00);
        }

        $base = $qty * $price;
        $discountAmount = $base * ($discountPercent / 100);
        $taxable = $base - $discountAmount;
        $taxAmount = $taxable * ($taxRate / 100);

        $total = $taxable + $taxAmount;

        return DocumentItem::create([
            'document_id' => $document->id,
            'product_id' => $itemData['product_id'] ?? null,
            'product_name' => $itemData['product_name'],
            'product_sku' => $itemData['product_sku'] ?? null,
            'product_barcode' => $itemData['product_barcode'] ?? null,
            'description' => $itemData['description'] ?? null,
            'quantity' => $qty,
            'unit_price' => $price,
            'tax_rate' => $taxRate,
            'discount_percent' => $discountPercent,
            'total' => $total,
        ]);
    }

    /**
     * Recalcula os totais e acumulados da fatura.
     */
    public function recalculateTotals(Document $document): void
    {
        $items = $document->items()->get();
        $subtotal = 0.00;
        $discountTotal = 0.00;
        $taxTotal = 0.00;

        foreach ($items as $item) {
            $lineSubtotal = $item->quantity * $item->unit_price;
            $lineDiscount = $lineSubtotal * ($item->discount_percent / 100);
            $lineTaxable = $lineSubtotal - $lineDiscount;
            $lineTax = $lineTaxable * ($item->tax_rate / 100);

            $subtotal += $lineSubtotal;
            $discountTotal += $lineDiscount;
            $taxTotal += $lineTax;
        }

        $document->update([
            'subtotal' => $subtotal,
            'discount_total' => $discountTotal,
            'tax_total' => $taxTotal,
            'grand_total' => $subtotal - $discountTotal + $taxTotal,
        ]);
    }

    /**
     * EMISSÃO E CONFIRMAÇÃO OFICIAL
     * Tranca as tabelas, gera o sequencial único fiscal e dá a baixa física de stock no armazém.
     */
    public function confirmAndEmit(int $documentId, ?Warehouse $warehouse = null): Document
    {
        return DB::transaction(function () use ($documentId, $warehouse) {

            // Bloqueio pessimista para evitar duplicação em concorrência
            $document = Document::lockForUpdate()->findOrFail($documentId);

            if ($document->status !== 'draft') {
                throw new BusinessRuleException('Este documento já se encontra emitido ou cancelado.');
            }

            // Bloqueia a empresa para que duas emissões simultâneas não ultrapassem o limite do plano
            $company = Company::withoutGlobalScopes()->lockForUpdate()->find($document->company_id);
            if ($company) {
                if ($company->isSubscriptionExpired()) {
                    throw new BusinessRuleException('A subscrição da sua empresa expirou. Por favor, regularize a sua conta para poder emitir documentos comerciais.');
                }

                // O rascunho ainda não conta (só contam os documentos já numerados) e o recibo
                // automático de um pagamento (RC) nunca é travado pelo limite.
                $limit = $company->limit('documents_month');
                if ($limit !== null && $document->document_type !== 'RC' && $company->getCurrentMonthDocumentsCount() >= $limit) {
                    $planName = $company->plan()?->name ?? 'atual';
                    throw new BusinessRuleException("Limite de faturamento atingido! O seu plano ({$planName}) permite emitir no máximo {$limit} documentos por mês. Faça o upgrade do seu plano para emitir mais.");
                }
            }

            // Validar regras de retificação para NC e ND
            if (in_array($document->document_type, ['NC', 'ND'])) {
                if (empty($document->referenced_document_id)) {
                    throw new BusinessRuleException('Documento de Referência obrigatório para '.($document->document_type === 'NC' ? 'Nota de Crédito' : 'Nota de Débito').'.');
                }

                $referencedDoc = Document::findOrFail($document->referenced_document_id);
                if ($referencedDoc->company_id !== $document->company_id) {
                    throw new BusinessRuleException('O documento retificado deve pertencer à mesma empresa.');
                }

                if (! in_array($referencedDoc->document_type, ['FT', 'FR'])) {
                    throw new BusinessRuleException('Apenas Faturas (FT) ou Faturas-Recibo (FR) podem ser retificadas.');
                }

                if (in_array($referencedDoc->status, ['draft', 'cancelled'])) {
                    throw new BusinessRuleException('O documento retificado deve estar emitido (Confirmado ou Pago).');
                }

                // Uma devolução de mercadoria não pode ser maior do que foi faturado, produto a produto
                if ($document->document_type === 'NC' && $document->returns_stock) {
                    $this->assertReturnWithinInvoice($document, $referencedDoc);
                }

                // Para Nota de Crédito (NC), validar valor máximo acumulado
                if ($document->document_type === 'NC') {
                    $alreadyCredited = Document::where('referenced_document_id', $referencedDoc->id)
                        ->where('document_type', 'NC')
                        ->whereNotIn('status', ['draft', 'cancelled'])
                        ->where('id', '!=', $document->id)
                        ->sum('grand_total');

                    $remainingToCredit = $referencedDoc->grand_total - $alreadyCredited;

                    if (round((float) $document->grand_total, 2) > round((float) $remainingToCredit, 2)) {
                        throw new BusinessRuleException('O valor total da Nota de Crédito ('.number_format($document->grand_total, 2, ',', '.').' MZN) excede o valor restante da fatura retificada ('.number_format($remainingToCredit, 2, ',', '.').' MZN).');
                    }
                }
            }

            // Tranca e obtém o sequencial correto da série ativa
            $series = DocumentSeries::lockForUpdate()->findOrFail($document->series_id);
            $sequence = $series->next_number;

            // Incrementa o número da série para a próxima emissão
            $series->next_number = $sequence + 1;
            $series->save();

            // Formatação do número fiscal (ex: FT A/2026/00148)
            $formattedNumber = sprintf(
                '%s %s/%d/%s',
                $document->document_type,
                $series->code,
                $series->year,
                str_pad((string) $sequence, 5, '0', STR_PAD_LEFT)
            );

            $status = $document->getInitialStatus();
            $paymentStatus = $document->getInitialPaymentStatus();

            $document->update([
                'status' => $status,
                'document_number' => $formattedNumber,
                'sequence_number' => $sequence,
                'payment_status' => $paymentStatus,
            ]);

            // Movimentação física de stock conforme as regras de negócio do tipo de documento
            if ($warehouse) {
                $document->processStock($this->stockService, $warehouse);
            } else {
                if ($document->requiresWarehouse()) {
                    throw new BusinessRuleException('Um armazém de saída/entrada é obrigatório para confirmar este documento, pois contém itens físicos.');
                }
            }

            // Registo e atualização de saldos de conta corrente do cliente
            $document->processFinancial();

            return $document->load('items');
        });
    }

    /**
     * Uma nota de crédito que devolve mercadoria só pode devolver, de cada produto com controlo de stock,
     * o que a fatura tem menos o que as outras notas de crédito já devolveram.
     */
    private function assertReturnWithinInvoice(Document $creditNote, Document $invoice): void
    {
        $creditNote->loadMissing('items');

        $invoiced = DocumentItem::where('document_id', $invoice->id)
            ->whereNotNull('product_id')
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(quantity) as qty')
            ->pluck('qty', 'product_id');

        $returned = DocumentItem::query()
            ->join('documents', 'documents.id', '=', 'document_items.document_id')
            ->where('documents.referenced_document_id', $invoice->id)
            ->where('documents.document_type', 'NC')
            ->where('documents.returns_stock', true)
            ->whereNotIn('documents.status', ['draft', 'cancelled'])
            ->where('documents.id', '!=', $creditNote->id)
            ->whereNotNull('document_items.product_id')
            ->groupBy('document_items.product_id')
            ->selectRaw('document_items.product_id, SUM(document_items.quantity) as qty')
            ->pluck('qty', 'product_id');

        foreach ($creditNote->items->whereNotNull('product_id')->groupBy('product_id') as $productId => $lines) {
            $product = Product::find($productId);

            if (! $product?->track_stock) {
                continue;
            }

            $quantity = (float) $lines->sum('quantity');
            $sold = (float) ($invoiced[$productId] ?? 0);
            $alreadyReturned = (float) ($returned[$productId] ?? 0);

            if ($quantity > $sold - $alreadyReturned + 0.0005) {
                throw new BusinessRuleException(
                    $sold <= 0
                        ? "{$product->name} não consta da fatura {$invoice->document_number}, por isso não pode ser devolvido."
                        : "Não pode devolver {$quantity} de {$product->name}: a fatura {$invoice->document_number} tem {$sold} e já foram devolvidos {$alreadyReturned}."
                );
            }
        }
    }

    /**
     * Regista pagamentos recebidos e faz a alocação amortizando as faturas de crédito em aberto (FIFO).
     */
    public function registerPayment(int $customerId, float $amount, string $method, ?string $reference = null): Payment
    {
        return DB::transaction(function () use ($customerId, $amount, $method, $reference) {
            $customer = Customer::lockForUpdate()->findOrFail($customerId);

            // Cria a transação de pagamento
            $payment = Payment::create([
                'company_id' => $customer->company_id,
                'customer_id' => $customer->id,
                'payment_method' => $method,
                'amount' => $amount,
                'payment_date' => $this->businessToday(),
                'reference' => $reference,
                'created_by' => Auth::id(),
            ]);

            // Deduz o saldo geral pendente do cliente
            $customer->decrement('balance', $amount);

            // Amortização das faturas pendentes por ordem de vencimento (FIFO)
            $remaining = $amount;
            $pendingInvoices = Document::where('customer_id', $customer->id)
                ->where('document_type', 'FT')
                ->whereIn('payment_status', ['unpaid', 'partial'])
                ->orderBy('due_date', 'asc')
                ->lockForUpdate()
                ->get();

            foreach ($pendingInvoices as $invoice) {
                if ($remaining <= 0) {
                    break;
                }

                // Calcula o montante em dívida na fatura
                $alreadyPaid = PaymentAllocation::where('document_id', $invoice->id)->sum('amount_allocated');
                $dueInInvoice = $invoice->grand_total - $alreadyPaid;

                if ($dueInInvoice <= 0) {
                    continue;
                }

                $allocationAmount = min($remaining, $dueInInvoice);

                // Cria o registo de alocação de liquidação
                PaymentAllocation::create([
                    'payment_id' => $payment->id,
                    'document_id' => $invoice->id,
                    'amount_allocated' => $allocationAmount,
                    'created_by' => Auth::id() ?? $payment->created_by,
                ]);

                $remaining -= $allocationAmount;
                $newDue = $dueInInvoice - $allocationAmount;

                // Atualiza o estado da fatura individual
                $invoice->update([
                    'payment_status' => $newDue <= 0 ? 'paid' : 'partial',
                    'status' => $newDue <= 0 ? 'paid' : 'partial',
                ]);

                if ($newDue <= 0) {
                    SystemNotification::create([
                        'company_id' => $invoice->company_id,
                        'type' => 'invoice_paid',
                        'title' => 'Fatura Liquidada',
                        'message' => "A fatura {$invoice->document_number} foi totalmente paga com a receção de ".number_format($allocationAmount, 2, ',', '.').' MZN.',
                        'link' => "/billing/invoices/{$invoice->id}",
                        'is_read' => false,
                    ]);
                }
            }

            // --- Geração do Recibo (RC) Automático ---
            $series = DocumentSeries::where('company_id', $customer->company_id)
                ->where('scope', 'billing')
                ->where('year', date('Y'))
                ->where('is_active', true)
                ->first();

            if ($series) {
                $rcData = [
                    'company_id' => $customer->company_id,
                    'series_id' => $series->id,
                    'customer_id' => $customer->id,
                    'customer_name' => $customer->name,
                    'customer_nuit' => $customer->nuit,
                    'customer_phone' => $customer->phone,
                    'customer_email' => $customer->email,
                    'customer_address' => $customer->address,
                    'document_type' => 'RC',
                    'status' => 'draft',
                    'issue_date' => $this->businessToday(),
                    'due_date' => $this->businessToday(),
                    'created_by' => Auth::id() ?? $payment->created_by,
                ];

                $rcDoc = Document::create($rcData);

                // Adicionar itens com base nas alocações feitas
                $allocations = PaymentAllocation::where('payment_id', $payment->id)->with('document')->get();
                $totalAllocated = 0;

                foreach ($allocations as $alloc) {
                    $desc = 'Pagamento da Fatura '.($alloc->document ? $alloc->document->document_number : '');
                    $this->addItem($rcDoc, [
                        'product_name' => $desc,
                        'quantity' => 1,
                        'unit_price' => $alloc->amount_allocated,
                        'tax_rate' => 0, // Já foi tributado na fatura
                        'discount_percent' => 0,
                    ]);
                    $totalAllocated += $alloc->amount_allocated;
                }

                $unallocated = $amount - $totalAllocated;
                if ($unallocated > 0) {
                    $this->addItem($rcDoc, [
                        'product_name' => 'Adiantamento / Pagamento Não Alocado',
                        'quantity' => 1,
                        'unit_price' => $unallocated,
                        'tax_rate' => 0,
                        'discount_percent' => 0,
                    ]);
                }

                $this->recalculateTotals($rcDoc);

                // Confirmar e Emitir Oficialmente o RC
                $this->confirmAndEmit($rcDoc->id, null);

                // Vincular o Payment ao Recibo para fácil consulta futura
                $rcNumber = Document::find($rcDoc->id)->document_number;
                $payment->update([
                    'reference' => ($payment->reference ? $payment->reference.' | ' : '').'Recibo: '.$rcNumber,
                ]);
            }

            return $payment->load('allocations');
        });
    }

    /**
     * Cancelamento / Estorno oficial de um documento.
     */
    public function cancel(int $documentId): Document
    {
        return DB::transaction(function () use ($documentId) {
            $document = Document::lockForUpdate()->findOrFail($documentId);

            if ($document->status === 'cancelled') {
                throw new BusinessRuleException('Este documento já se encontra cancelado.');
            }

            // Se for rascunho, apenas cancelamos o estado
            if ($document->status === 'draft') {
                $document->update([
                    'status' => 'cancelled',
                    'cancelled_by' => Auth::id(),
                ]);

                return $document;
            }

            // O stock só se reverte no armazém onde este documento o movimentou. Sem movimentos
            // (serviços, documentos sem itens físicos) não há nada a reverter, nem armazém a adivinhar.
            $warehouseId = StockMovement::where('source_type', 'document')
                ->where('source_id', $document->id)
                ->value('warehouse_id');

            if ($warehouseId) {
                $document->reverseStock($this->stockService, Warehouse::withTrashed()->findOrFail($warehouseId));
            }

            // Reverte a atualização de saldos de conta corrente do cliente
            $document->reverseFinancial();

            // Atualiza status e registo de cancelamento
            $document->update([
                'status' => 'cancelled',
                'cancelled_by' => Auth::id(),
            ]);

            SystemNotification::create([
                'company_id' => $document->company_id,
                'type' => 'document_cancelled',
                'title' => 'Documento Cancelado',
                'message' => "O documento {$document->document_number} ({$document->document_type}) foi cancelado.",
                'link' => $document->showUrl(),
                'is_read' => false,
            ]);

            return $document->load('items');
        });
    }

    /**
     * Atualização de um Rascunho Documental (Draft).
     */
    public function updateDraft(int $documentId, array $payload): Document
    {
        return DB::transaction(function () use ($documentId, $payload) {
            $document = Document::lockForUpdate()->findOrFail($documentId);

            if ($document->status !== 'draft') {
                throw new BusinessRuleException('Apenas rascunhos podem ser editados.');
            }

            $document->update([
                'customer_id' => $payload['customer_id'] ?? null,
                'customer_name' => $payload['customer_name'] ?? 'Consumidor Final',
                'customer_nuit' => $payload['customer_nuit'] ?? '999999999',
                'customer_phone' => $payload['customer_phone'] ?? null,
                'customer_email' => $payload['customer_email'] ?? null,
                'customer_address' => $payload['customer_address'] ?? 'Maputo, Moçambique',
                'issue_date' => $payload['issue_date'] ?? $document->issue_date,
                'due_date' => $payload['due_date'] ?? $document->due_date,
                'notes' => $payload['notes'] ?? null,
                'referenced_document_id' => $payload['referenced_document_id'] ?? null,
                'returns_stock' => $document->document_type === 'NC' && ! empty($payload['returns_stock']),
            ]);

            // Limpa os itens antigos e insere os novos
            $document->items()->delete();

            if (! empty($payload['items'])) {
                foreach ($payload['items'] as $item) {
                    $this->addItem($document, $item);
                }
            }

            $this->recalculateTotals($document);

            return $document->load('items');
        });
    }
}
