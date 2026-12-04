<?php

namespace App\Services;

use App\Models\CreditCardPurchase;
use App\Models\Setting;
use App\Models\VariableExpense;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Quanto o titular gasta por ciclo com o dia a dia — mercado, combustível,
 * alimentação, lazer. Os ciclos futuros só têm fixos, parcelas e recorrentes, e
 * sem esta estimativa a projeção fica otimista.
 *
 * A sugestão é a média dos últimos ciclos fechados: compras à vista no cartão
 * (do titular, sem assinatura nem ajuste) mais débitos e Pix da conta (sem os
 * ajustes de conta fixa e de salário, que não são gasto do dia a dia).
 */
class VariableSpendingEstimate
{
    public const CYCLES = 3;

    public function current(): float
    {
        return (float) Setting::get(Setting::VARIABLE_SPENDING_ESTIMATE, 0);
    }

    public function set(float $amount): void
    {
        Setting::put(Setting::VARIABLE_SPENDING_ESTIMATE, round($amount, 2));
    }

    /** @return array{average: float, cycles: Collection} */
    public function suggestion(?Carbon $today = null): array
    {
        $currentMonth = Carbon::instance(BillingPeriod::current($today)['end'])->startOfMonth();

        $cycles = collect(range(self::CYCLES, 1))->map(function (int $back) use ($currentMonth) {
            $month = $currentMonth->copy()->subMonthsNoOverflow($back);
            $period = BillingPeriod::for($month);
            $range = [$period['start']->toDateString(), $period['end']->copy()->endOfDay()];

            $card = (float) CreditCardPurchase::query()
                ->charged()
                ->whereNull('third_party_name')
                ->where('installments', 1)
                ->where('is_recurring', false)
                ->where('description', 'not like', CreditCardPurchase::ADJUSTMENT_PREFIX.'%')
                ->whereBetween('purchased_at', $range)
                ->sum('total_amount');

            $account = (float) VariableExpense::query()
                ->where('description', 'not like', CreditCardPurchase::ADJUSTMENT_PREFIX.'%')
                ->whereBetween('paid_at', $range)
                ->sum('amount');

            return [
                'month' => $month,
                'start' => $period['start'],
                'end' => $period['end'],
                'card' => round($card, 2),
                'account' => round($account, 2),
                'total' => round($card + $account, 2),
            ];
        });

        return [
            'average' => round($cycles->avg('total'), 2),
            'cycles' => $cycles,
        ];
    }
}
