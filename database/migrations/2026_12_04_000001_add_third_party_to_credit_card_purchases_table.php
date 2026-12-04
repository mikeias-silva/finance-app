<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Compra de outra pessoa no cartão do titular: o banco cobra dele, então a
 * parcela continua na fatura. third_party_name diz de quem é a compra, e
 * expect_reimbursement se a devolução prevista entra na projeção como entrada.
 *
 * Não converte as compras marcadas "fora dos cálculos": quais são de terceiro
 * só o titular sabe, e quem decide é o comando purchases:convert-third-party.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_card_purchases', function (Blueprint $table) {
            $table->string('third_party_name')->nullable()->after('excluded_from_projection');
            $table->boolean('expect_reimbursement')->default(false)->after('third_party_name');
        });
    }

    public function down(): void
    {
        Schema::table('credit_card_purchases', function (Blueprint $table) {
            $table->dropColumn(['third_party_name', 'expect_reimbursement']);
        });
    }
};
