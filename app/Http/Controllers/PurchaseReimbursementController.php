<?php

namespace App\Http\Controllers;

use App\Models\CreditCardPurchase;
use App\Models\VariableIncome;
use App\Services\IncomeClassification;
use App\Services\ThirdPartyPurchases;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Confirma à mão a devolução de uma compra de terceiro que a importação não
 * reconheceu sozinha. O dinheiro sempre chega na conta, então a confirmação é
 * escolher o crédito que já está lá: um reembolso nunca existe sem dinheiro.
 */
class PurchaseReimbursementController extends Controller
{
    public function create(Request $request, CreditCardPurchase $purchase, ThirdPartyPurchases $thirdParty): View
    {
        abort_unless($purchase->isThirdParty(), 404);

        return view('purchases.reimburse', [
            'purchase' => $purchase,
            'installments' => $thirdParty->installments($purchase),
            'selected' => $request->integer('installment') ?: null,
            'credits' => VariableIncome::query()
                ->income()
                ->whereNotNull('identifier')
                ->where('received_at', '>=', $purchase->purchased_at)
                ->orderByDesc('received_at')
                ->orderByDesc('id')
                ->limit(60)
                ->get(),
        ]);
    }

    public function store(Request $request, CreditCardPurchase $purchase, IncomeClassification $classification): RedirectResponse
    {
        abort_unless($purchase->isThirdParty(), 404);

        $data = $request->validate([
            'variable_income_id' => [
                'required',
                Rule::exists('variable_incomes', 'id')->where('kind', VariableIncome::KIND_INCOME),
            ],
        ]);

        $classification->apply(
            VariableIncome::findOrFail($data['variable_income_id']),
            VariableIncome::KIND_REIMBURSEMENT,
            $purchase->id,
        );

        return redirect()
            ->route('dashboard3')
            ->with('success', "Recebimento confirmado em {$purchase->description}.");
    }
}
