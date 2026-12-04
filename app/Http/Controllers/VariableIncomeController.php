<?php

namespace App\Http\Controllers;

use App\Models\CreditCardPurchase;
use App\Models\VariableIncome;
use App\Services\BillingPeriod;
use App\Services\IncomeClassification;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class VariableIncomeController extends Controller
{
    public function index(Request $request): View
    {
        $month = $request->input('month', now()->format('Y-m'));

        $period = BillingPeriod::for(Carbon::parse($month.'-01'));
        $start = $period['start'];
        $end = $period['end'];
        // Da abertura (os dias soltos antes do salário já são deste ciclo) até o
        // fim do último dia.
        $range = BillingPeriod::range(Carbon::parse($month.'-01'));

        $incomes = VariableIncome::query()
            ->with('reimbursement.purchase', 'realizes')
            ->whereBetween('received_at', $range)
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        // Reembolso e transferência entre contas próprias aparecem na lista, mas
        // não são receita.
        $currentMonthTotal = VariableIncome::query()
            ->income()
            ->whereBetween('received_at', $range)
            ->sum('amount');

        $totalAmount = VariableIncome::query()->income()->sum('amount');

        return view('variable-incomes.index', compact('incomes', 'currentMonthTotal', 'totalAmount', 'month', 'start', 'end'));
    }

    public function create(): View
    {
        return view('variable-incomes.create');
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate($this->fieldRules());
        VariableIncome::create($request->only('description', 'amount', 'received_at'));

        return redirect()
            ->route('variable-incomes.index')
            ->with('success', 'Rendimento variável cadastrado com sucesso.');
    }

    public function show(VariableIncome $variableIncome): RedirectResponse
    {
        return redirect()->route('variable-incomes.edit', $variableIncome);
    }

    public function edit(VariableIncome $variableIncome): View
    {
        $variableIncome->load('reimbursement');

        return view('variable-incomes.edit', [
            'variableIncome' => $variableIncome,
            'kinds' => VariableIncome::KINDS,
            'thirdPartyPurchases' => CreditCardPurchase::thirdParty()->with('creditCard')->orderByDesc('purchased_at')->get(),
            'forecasts' => $this->forecastsNear($variableIncome),
        ]);
    }

    public function update(Request $request, VariableIncome $variableIncome, IncomeClassification $classification): RedirectResponse
    {
        $data = $request->validate($this->fieldRules() + [
            'kind' => ['required', Rule::in(array_keys(VariableIncome::KINDS))],
            'purchase_id' => [
                'nullable',
                'required_if:kind,'.VariableIncome::KIND_REIMBURSEMENT,
                Rule::exists('credit_card_purchases', 'id')->whereNotNull('third_party_name')->where('excluded_from_projection', 0),
            ],
            'realizes_id' => [
                'nullable',
                Rule::exists('variable_incomes', 'id')->where('kind', VariableIncome::KIND_INCOME)->whereNull('identifier'),
                Rule::notIn([$variableIncome->id]),
            ],
        ]);

        $variableIncome->update($request->only('description', 'amount', 'received_at'));
        $classification->apply(
            $variableIncome,
            $data['kind'],
            isset($data['purchase_id']) ? (int) $data['purchase_id'] : null,
            isset($data['realizes_id']) ? (int) $data['realizes_id'] : null,
        );

        return redirect()
            ->route('variable-incomes.index')
            ->with('success', 'Rendimento variável atualizado com sucesso.');
    }

    public function destroy(VariableIncome $variableIncome): RedirectResponse
    {
        $variableIncome->delete();

        return redirect()
            ->route('variable-incomes.index')
            ->with('success', 'Rendimento variável excluído com sucesso.');
    }

    private function fieldRules(): array
    {
        return [
            'description' => ['required', 'string'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'received_at' => ['required', 'date'],
        ];
    }

    /**
     * Receitas previstas à mão (sem identificador do extrato) perto da data do
     * crédito: são as que ele pode estar realizando.
     */
    private function forecastsNear(VariableIncome $income): Collection
    {
        $date = Carbon::parse($income->received_at);

        return VariableIncome::query()
            ->income()
            ->whereNull('identifier')
            ->whereKeyNot($income->id)
            ->whereBetween('received_at', [$date->copy()->subDays(45)->toDateString(), $date->copy()->addDays(45)->toDateString()])
            ->orderBy('received_at')
            ->get();
    }
}
