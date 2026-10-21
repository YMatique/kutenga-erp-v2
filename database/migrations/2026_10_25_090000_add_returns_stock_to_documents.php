<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            // Só tem significado nas notas de crédito: devolveu (ou devolve) mercadoria ao stock, ou é só
            // uma correção financeira (preço, desconto, erro de faturação) que não mexe no stock.
            $table->boolean('returns_stock')->default(false)->after('referenced_document_id');
        });

        // Até aqui toda a nota de crédito repunha stock: as que já existem (emitidas, canceladas ou
        // ainda em rascunho) ficam como devolução, para o histórico e o cancelamento continuarem coerentes.
        DB::table('documents')->where('document_type', 'NC')->update(['returns_stock' => true]);
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn('returns_stock');
        });
    }
};
