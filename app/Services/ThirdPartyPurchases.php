<?php

namespace App\Services;

use App\Models\CreditCardPurchase;
use App\Models\PurchaseReimbursement;
use App\Models\VariableIncome;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Compras de outras pessoas no cartão do titular e o dinheiro que elas devolvem.
 *
 * A parcela é cobrada do titular e sai na fatura como qualquer outra. A
 * devolução chega por Pix na conta e fica ligada à compra como reembolso — não
 * como receita, que somaria um dinheiro que só repõe a fatura.
 */
class ThirdPartyPurchases
{
    /** Folga depois da última parcela para uma devolução feita com atraso. */
    private const GRACE_MONTHS = 3;

    /** Quantas parcelas a receber o painel mostra por compra. */
    private const UPCOMING = 3;

    public function __construct(
        private readonly ProjectionService $projection,
        private readonly DescriptionMatcher $matcher,
    ) {}

    /**
     * A compra de terceiro que este crédito do extrato devolve, se dá para dizer
     * com segurança. O nome do dono na descrição decide entre as compras; sem
     * ele, só um valor que seja múltiplo exato da parcela de uma única compra —
     * quem devolve manda uma ou mais parcelas inteiras (R$ 1.012 = 2 × R$ 506).
     * Na dúvida, nenhuma: o crédito entra como receita e o titular classifica.
     */
    public function purchaseForCredit(array $transaction): ?CreditCardPurchase
    {
        $amount = round((float) ($transaction['amount'] ?? 0), 2);

        if ($amount <= 0) {
            return null;
        }

        $date = Carbon::parse($transaction['date'])->startOfDay();
        $description = $transaction['description'] ?? '';

        $open = $this->purchases()->filter(fn (CreditCardPurchase $p) => $this->canReceive($p, $amount, $date));

        $named = $open->filter(fn (CreditCardPurchase $p) => $this->matcher->containsAllWords($p->third_party_name, $description));

        if ($named->count() === 1) {
            return $named->first();
        }

        $byValue = ($named->isNotEmpty() ? $named : $open)
            ->filter(fn (CreditCardPurchase $p) => $this->isWholeInstallments($p, $amount));

        return $byValue->count() === 1 ? $byValue->first() : null;
    }

    /** Liga o crédito à compra. Reclassificar o mesmo crédito troca a compra, não duplica. */
    public function link(VariableIncome $income, CreditCardPurchase $purchase): PurchaseReimbursement
    {
        $income->update(['kind' => VariableIncome::KIND_REIMBURSEMENT, 'realizes_id' => null]);

        return PurchaseReimbursement::updateOrCreate(
            ['variable_income_id' => $income->id],
            [
                'credit_card_purchase_id' => $purchase->id,
                'amount' => $income->amount,
                'received_at' => $income->received_at,
            ]
        );
    }

    /**
     * Converte uma compra ignorada em compra de terceiro. As devoluções antigas
     * não estão no banco — a importação as descartava —, então as parcelas que
     * já voltaram entram como um reembolso manual, sem crédito do extrato, para
     * não aparecerem como "falta receber".
     */
    public function convert(CreditCardPurchase $purchase, string $name, bool $expectReimbursement, int $installmentsAlreadyReturned, Carbon $returnedOn): void
    {
        $purchase->update([
            'excluded_from_projection' => false,
            'third_party_name' => trim($name),
            'expect_reimbursement' => $expectReimbursement,
        ]);

        $returned = min($installmentsAlreadyReturned, (int) $purchase->installments);

        if ($returned > 0) {
            $purchase->reimbursements()->create([
                'amount' => round($purchase->installmentAmount() * $returned, 2),
                'received_at' => $returnedOn->toDateString(),
                'notes' => "Parcelas 1 a {$returned} devolvidas antes da conversão",
            ]);
        }
    }

    /**
     * A situação de cada compra de terceiro ainda em curso, agrupada por dono:
     * total, recebido, adiantado (devolvido antes de a parcela vencer), em
     * atraso (venceu e não voltou), falta receber e as próximas parcelas.
     */
    public function ledger(?Carbon $today = null): Collection
    {
        $currentMonth = Carbon::instance(BillingPeriod::current($today)['end'])->startOfMonth();

        return $this->purchases()
            ->map(fn (CreditCardPurchase $p) => $this->summary($p, $currentMonth))
            ->filter(fn (array $s) => $s['remaining'] > 0 || $s['last_month']->gte($currentMonth))
            ->groupBy('third_party_name')
            ->map(fn (Collection $purchases, string $name) => [
                'name' => $name,
                'total' => round($purchases->sum('total'), 2),
                'received' => round($purchases->sum('received'), 2),
                'remaining' => round($purchases->sum('remaining'), 2),
                'purchases' => $purchases->values(),
            ])
            ->sortBy('name')
            ->values();
    }

    private function summary(CreditCardPurchase $purchase, Carbon $currentMonth): array
    {
        $schedule = collect($this->projection->installmentSchedule($purchase));
        $received = round((float) $purchase->reimbursements_sum_amount, 2);
        $installment = $purchase->installmentAmount();
        $total = round((float) $purchase->total_amount, 2);

        $dueSoFar = round($schedule->filter(fn (array $o) => $o['month']->lte($currentMonth))->count() * $installment, 2);

        return [
            'id' => $purchase->id,
            'third_party_name' => $purchase->third_party_name,
            'description' => $purchase->description,
            'card' => $purchase->creditCard->name,
            'expect_reimbursement' => (bool) $purchase->expect_reimbursement,
            'installments' => (int) $purchase->installments,
            'installment_amount' => $installment,
            'total' => $total,
            'received' => $received,
            'remaining' => round(max(0, $total - $received), 2),
            'covered_installments' => min((int) $purchase->installments, (int) floor(($received + 0.005) / $installment)),
            'advanced' => round(max(0, $received - $dueSoFar), 2),
            'overdue' => round(max(0, $dueSoFar - $received), 2),
            'last_month' => $schedule->last()['month'] ?? $currentMonth,
            'upcoming' => $schedule
                ->filter(fn (array $o) => $o['month']->gt($currentMonth))
                ->map(fn (array $o) => [
                    'installment' => $o['installment'],
                    'month' => $o['month'],
                    'amount' => $purchase->uncoveredPart($o['installment'], $received),
                ])
                ->filter(fn (array $o) => $o['amount'] > 0)
                ->take(self::UPCOMING)
                ->values(),
        ];
    }

    private function purchases(): Collection
    {
        return CreditCardPurchase::thirdParty()
            ->with('creditCard')
            ->withSum('reimbursements', 'amount')
            ->orderBy('purchased_at')
            ->get();
    }

    /** Ainda há o que devolver, e o crédito cabe no que falta e na janela da compra. */
    private function canReceive(CreditCardPurchase $purchase, float $amount, Carbon $date): bool
    {
        $open = round((float) $purchase->total_amount - (float) $purchase->reimbursements_sum_amount, 2);
        $start = Carbon::parse($purchase->purchased_at)->startOfDay();
        $end = $start->copy()->addMonths((int) $purchase->installments + self::GRACE_MONTHS);

        return $amount <= $open + 0.01 && $date->betweenIncluded($start, $end);
    }

    private function isWholeInstallments(CreditCardPurchase $purchase, float $amount): bool
    {
        $installment = (int) round($purchase->installmentAmount() * 100);

        return $installment > 0 && (int) round($amount * 100) % $installment === 0;
    }
}
