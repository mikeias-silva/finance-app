<?php

namespace App\Services;

use App\Models\CreditCardPurchase;
use App\Models\VariableIncome;
use Illuminate\Support\Facades\DB;

/**
 * Diz o que um crédito na conta é de verdade. A linha continua em
 * variable_incomes — a importação a reconhece por (data, valor) e não a recria —
 * e o tipo decide como ela entra na projeção.
 */
class IncomeClassification
{
    public function __construct(private readonly ThirdPartyPurchases $thirdParty) {}

    public function apply(VariableIncome $income, string $kind, ?int $purchaseId = null, ?int $realizesId = null): void
    {
        DB::transaction(function () use ($income, $kind, $purchaseId, $realizesId) {
            if ($kind === VariableIncome::KIND_REIMBURSEMENT) {
                $this->thirdParty->link($income, CreditCardPurchase::findOrFail($purchaseId));

                return;
            }

            $income->reimbursement()->delete();
            $income->update([
                'kind' => $kind,
                // Só receita realiza uma previsão de receita.
                'realizes_id' => $kind === VariableIncome::KIND_INCOME ? $realizesId : null,
            ]);
        });
    }
}
