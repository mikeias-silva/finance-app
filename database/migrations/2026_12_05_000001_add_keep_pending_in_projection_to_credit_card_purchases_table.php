<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Parcela de terceiro pendente (a fatura venceu e a devolução não veio) sai da
 * projeção como entrada prevista. Esta opção, por compra, a mantém.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_card_purchases', function (Blueprint $table) {
            $table->boolean('keep_pending_in_projection')->default(false)->after('expect_reimbursement');
        });
    }

    public function down(): void
    {
        Schema::table('credit_card_purchases', function (Blueprint $table) {
            $table->dropColumn('keep_pending_in_projection');
        });
    }
};
