<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dinheiro devolvido pelo dono de uma compra de terceiro. Quando veio pelo
 * extrato, aponta o crédito importado (um crédito, um reembolso); sem ele, é
 * registro manual — os reembolsos antigos que a importação descartava.
 *
 * As parcelas cobertas não são gravadas: saem da soma dos reembolsos, na ordem
 * das parcelas, e uma coluna guardada ficaria errada a cada reembolso novo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_reimbursements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('credit_card_purchase_id')->constrained()->cascadeOnDelete();
            $table->foreignId('variable_income_id')->nullable()->unique()->constrained()->cascadeOnDelete();
            $table->decimal('amount', 10, 2);
            $table->date('received_at');
            $table->string('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_reimbursements');
    }
};
