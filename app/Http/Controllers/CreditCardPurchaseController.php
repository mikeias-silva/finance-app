<?php

namespace App\Http\Controllers;

use App\Models\CreditCard;
use App\Models\CreditCardPurchase;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CreditCardPurchaseController extends Controller
{
    public function index(Request $request): View
    {
        $cards = CreditCard::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        $purchases = CreditCardPurchase::query()
            ->with('creditCard')
            ->when($request->filled('card'), function ($query) use ($request) {
                $query->where('credit_card_id', $request->integer('card'));
            })
            ->orderByDesc('purchased_at')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        return view('purchases.index', compact('purchases', 'cards'));
    }

    public function create(): View
    {
        $cards = CreditCard::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        return view('purchases.create', compact('cards'));
    }

    public function store(Request $request): RedirectResponse
    {
        CreditCardPurchase::create($this->validateData($request));

        return redirect()
            ->route('purchases.index')
            ->with('success', 'Compra parcelada cadastrada com sucesso.');
    }

    public function show(CreditCardPurchase $purchase): RedirectResponse
    {
        return redirect()->route('purchases.edit', $purchase);
    }

    public function edit(CreditCardPurchase $purchase): View
    {
        $cards = CreditCard::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        return view('purchases.edit', [
            'purchase' => $purchase,
            'cards' => $cards,
        ]);
    }

    public function update(Request $request, CreditCardPurchase $purchase): RedirectResponse
    {
        $purchase->update($this->validateData($request));

        return redirect()
            ->route('purchases.index')
            ->with('success', 'Compra parcelada atualizada com sucesso.');
    }

    public function destroy(CreditCardPurchase $purchase): RedirectResponse
    {
        $purchase->delete();

        return redirect()
            ->route('purchases.index')
            ->with('success', 'Compra parcelada excluída com sucesso.');
    }

    private function validateData(Request $request): array
    {
        $data = $request->validate([
            'credit_card_id' => ['required', 'exists:credit_cards,id'],
            'description' => ['required', 'string'],
            'total_amount' => ['required', 'numeric', 'min:0.01'],
            'installments' => ['required', 'integer', 'min:1', 'max:60'],
            'purchased_at' => ['required', 'date'],
            'treatment' => ['nullable', Rule::in([
                CreditCardPurchase::TREATMENT_OWN,
                CreditCardPurchase::TREATMENT_THIRD_PARTY,
                CreditCardPurchase::TREATMENT_IGNORED,
            ])],
            'third_party_name' => ['nullable', 'required_if:treatment,'.CreditCardPurchase::TREATMENT_THIRD_PARTY, 'string', 'max:255'],
        ]);

        $treatment = $data['treatment'] ?? CreditCardPurchase::TREATMENT_OWN;
        $thirdParty = $treatment === CreditCardPurchase::TREATMENT_THIRD_PARTY;
        unset($data['treatment']);

        return [
            'excluded_from_projection' => $treatment === CreditCardPurchase::TREATMENT_IGNORED,
            'third_party_name' => $thirdParty ? trim($data['third_party_name']) : null,
            // Checkbox desmarcado não vem no formulário.
            'expect_reimbursement' => $thirdParty && $request->boolean('expect_reimbursement'),
            'keep_pending_in_projection' => $thirdParty && $request->boolean('keep_pending_in_projection'),
        ] + $data;
    }
}
