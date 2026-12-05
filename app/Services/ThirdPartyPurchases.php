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
    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_ADVANCED = 'advanced';

    public const STATUS_EXPECTED = 'expected';

    public const STATUS_PENDING = 'pending';

    public const STATUS_LABELS = [
        self::STATUS_CONFIRMED => 'Confirmada',
        self::STATUS_ADVANCED => 'Adiantada',
        self::STATUS_EXPECTED => 'Prevista',
        self::STATUS_PENDING => 'Pendente',
    ];

    /** Folga depois da última parcela para uma devolução feita com atraso. */
    private const GRACE_MONTHS = 3;

    public function __construct(
        private readonly ProjectionService $projection,
        private readonly DescriptionMatcher $matcher,
    ) {}

    /**
     * A compra de terceiro que este crédito do extrato devolve, se dá para dizer
     * com segurança. Quem devolve manda parcelas inteiras (R$ 1.012 = 2 × R$ 506):
     * valor quebrado não é reembolso, mesmo vindo do dono da compra — a pessoa
     * também manda Pix por outros motivos.
     *
     * Com nome na descrição, ele precisa ser o do dono; se a pessoa tem mais de
     * uma compra que fecha com o valor, vai para a mais antiga. Sem nome, o valor
     * precisa fechar com uma única compra. Na dúvida, nenhuma: o crédito entra
     * como receita e o titular liga à mão.
     */
    public function purchaseForCredit(array $transaction): ?CreditCardPurchase
    {
        $amount = round((float) ($transaction['amount'] ?? 0), 2);

        if ($amount <= 0) {
            return null;
        }

        $date = Carbon::parse($transaction['date'])->startOfDay();
        $description = $transaction['description'] ?? '';

        $candidates = $this->purchases()->filter(fn (CreditCardPurchase $p) => $this->canReceive($p, $amount, $date)
            && $this->isWholeInstallments($p, $amount));

        if ($this->payerName($description) === null) {
            return $candidates->count() === 1 ? $candidates->first() : null;
        }

        return $candidates
            ->first(fn (CreditCardPurchase $p) => $this->matcher->containsAllWords($p->third_party_name, $description));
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
     * Cada parcela da compra com o seu status. O dinheiro devolvido é aplicado
     * em ordem, da parcela 1 em diante:
     * - coberta por Pix recebido antes do fechamento da fatura dela: Adiantada;
     * - coberta no fechamento ou depois: Confirmada (com o Pix que a completou);
     * - não coberta, fatura ainda por vencer: Prevista;
     * - não coberta, fatura vencida: Pendente.
     * A coberta em parte segue Prevista ou Pendente, com o que falta.
     */
    public function installments(CreditCardPurchase $purchase, ?Carbon $today = null): Collection
    {
        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $amount = $purchase->installmentAmount();

        // Cada reembolso com o quanto dele ainda não foi aplicado.
        $pool = $purchase->reimbursements()->with('income')->orderBy('received_at')->orderBy('id')->get()
            ->map(fn (PurchaseReimbursement $r) => ['reimbursement' => $r, 'left' => (float) $r->amount])
            ->all();
        $cursor = 0;

        return collect($this->projection->installmentSchedule($purchase))->map(function (array $o) use ($amount, $today, &$pool, &$cursor) {
            $covered = 0.0;
            $completedBy = null;

            while ($covered < $amount - 0.005 && $cursor < count($pool)) {
                $take = min($pool[$cursor]['left'], $amount - $covered);
                $covered = round($covered + $take, 2);
                $pool[$cursor]['left'] = round($pool[$cursor]['left'] - $take, 2);
                $completedBy = $pool[$cursor]['reimbursement'];

                if ($pool[$cursor]['left'] <= 0.005) {
                    $cursor++;
                }
            }

            $missing = round(max(0, $amount - $covered), 2);

            $status = match (true) {
                $missing <= 0 && $completedBy->received_at->lt($o['closing']) => self::STATUS_ADVANCED,
                $missing <= 0 => self::STATUS_CONFIRMED,
                $o['due']->lt($today) => self::STATUS_PENDING,
                default => self::STATUS_EXPECTED,
            };

            return [
                'installment' => $o['installment'],
                'month' => $o['month'],
                'closing' => $o['closing'],
                'due' => $o['due'],
                'amount' => $amount,
                'covered' => $covered,
                'missing' => $missing,
                'status' => $status,
                'label' => self::STATUS_LABELS[$status],
                // O Pix que fechou a parcela: data e descrição do extrato.
                'confirmed_at' => $missing <= 0 ? $completedBy->received_at : null,
                'confirmed_by' => $missing <= 0
                    ? ($completedBy->income?->description ?? $completedBy->notes ?? 'Registro manual')
                    : null,
            ];
        });
    }

    /**
     * A situação de cada compra de terceiro ainda em curso, agrupada por dono:
     * total, recebido, adiantado, pendente, falta receber e cada parcela.
     */
    public function ledger(?Carbon $today = null): Collection
    {
        $today = ($today ?? Carbon::today())->copy()->startOfDay();

        return $this->purchases()
            ->map(fn (CreditCardPurchase $p) => $this->summary($p, $today))
            ->filter(fn (array $s) => $s['remaining'] > 0 || $s['installments_detail']->contains(
                fn (array $i) => $i['due']->gte($today)
            ))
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

    /**
     * Parcelas pendentes de todas as compras, para o aviso no topo do painel:
     * "Vanilda: parcela 3/10 de R$ 506,00 pendente desde 01/02".
     */
    public function pendingAlerts(Collection $ledger): Collection
    {
        return $ledger->flatMap(fn (array $person) => $person['purchases']->flatMap(
            fn (array $purchase) => $purchase['installments_detail']
                ->where('status', self::STATUS_PENDING)
                ->map(fn (array $i) => [
                    'name' => $person['name'],
                    'description' => $purchase['description'],
                    'installment' => $i['installment'],
                    'installments' => $purchase['installments'],
                    'missing' => $i['missing'],
                    'since' => $i['due'],
                ])
        ))->sortBy(fn (array $a) => $a['since']->toDateString())->values();
    }

    private function summary(CreditCardPurchase $purchase, Carbon $today): array
    {
        $installments = $this->installments($purchase, $today);
        $received = round((float) $purchase->reimbursements_sum_amount, 2);
        $total = round((float) $purchase->total_amount, 2);

        return [
            'id' => $purchase->id,
            'third_party_name' => $purchase->third_party_name,
            'description' => $purchase->description,
            'card' => $purchase->creditCard->name,
            'expect_reimbursement' => (bool) $purchase->expect_reimbursement,
            'keep_pending_in_projection' => (bool) $purchase->keep_pending_in_projection,
            'installments' => (int) $purchase->installments,
            'installment_amount' => $purchase->installmentAmount(),
            'total' => $total,
            'received' => $received,
            'remaining' => round(max(0, $total - $received), 2),
            'advanced' => round($installments->where('status', self::STATUS_ADVANCED)->sum('amount'), 2),
            'pending' => round($installments->where('status', self::STATUS_PENDING)->sum('missing'), 2),
            'installments_detail' => $installments,
        ];
    }

    private function purchases(): Collection
    {
        return CreditCardPurchase::thirdParty()
            ->with('creditCard')
            ->withSum('reimbursements', 'amount')
            ->orderBy('purchased_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * O nome de quem mandou, como o Pluggy põe na descrição
     * ("Transferência Recebida|Vanilda da Silva de Azevedo"). Sem ele, null.
     */
    private function payerName(string $description): ?string
    {
        $name = trim((string) strstr($description, '|'), "| \t");

        return $name === '' ? null : $name;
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
