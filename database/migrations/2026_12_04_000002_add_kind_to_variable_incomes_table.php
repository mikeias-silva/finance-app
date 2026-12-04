<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O que um crédito na conta é de verdade. A linha importada fica onde está — a
 * reconciliação do import conta as linhas por (data, valor), e apagá-la faria a
 * próxima importação recriá-la — e o tipo decide como ela entra na projeção.
 *
 * realizes_id liga um crédito à receita prevista que ele realiza, para a
 * previsão encolher em vez de somar com o dinheiro que já chegou.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('variable_incomes', function (Blueprint $table) {
            $table->string('kind', 20)->default('income')->after('amount');
            $table->foreignId('realizes_id')->nullable()->after('kind')
                ->constrained('variable_incomes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('variable_incomes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('realizes_id');
            $table->dropColumn('kind');
        });
    }
};
