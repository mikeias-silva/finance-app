<?php

namespace App\Services;

use App\Models\CreditCard;
use App\Models\CreditCardPurchase;
use App\Models\FixedExpense;
use App\Models\InvestmentTransaction;
use App\Models\PurchaseReimbursement;
use App\Models\RecurringIncome;
use App\Models\Salary;
use App\Models\Setting;
use App\Models\StatementPayment;
use App\Models\VariableExpense;
use App\Models\VariableIncome;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use WeakMap;

class ProjectionService
{
    private const CAIXA_CARD = 'Caixa - Visa';

    /** Calendário de parcelas por compra, calculado uma vez por objeto carregado. */
    private WeakMap $schedules;

    public function __construct()
    {
        $this->schedules = new WeakMap;
    }

    public function project(Carbon $from, Carbon $to): Collection
    {
        $months = collect();
        $current = $from->copy()->startOfMonth();
        $purchases = $this->chargedPurchases();
        $estimate = (float) Setting::get(Setting::VARIABLE_SPENDING_ESTIMATE, 0);

        while ($current->lte($to)) {
            $period = BillingPeriod::for($current);
            $cardExpenses = $this->cardExpensesFor($purchases, $current);
            $variableExpenses = $this->variableExpensesForMonth($current);

            $months->put($current->format('Y-m'), [  // put, não push
                'month' => $current->copy(),
                'period_start' => $period['start'],
                'period_end' => $period['end'],
                'period_opens' => $period['opens'],
                'card_expenses' => $cardExpenses,
                'fixed_expenses' => $this->fixedExpensesForMonth($current),
                'salary' => $this->salaryForMonth($current),
                'variable_income' => $this->variableIncomesForMonth($current),
                'recurring_income' => $this->recurringIncomesForMonth($current),
                'reimbursements' => $this->reimbursementsForMonth($current),
                'third_party_receivable' => $this->receivablesIn($cardExpenses, $purchases),
                'variable_expenses' => $variableExpenses,
                'variable_estimate' => $period['end']->lt(Carbon::today())
                    ? 0.0
                    : $this->estimateStillToSpend($estimate, $cardExpenses, $variableExpenses),
                'color' => 'gray', // default, será atualizado depois
            ]);
            $current->addMonth();
        }

        return $months->map(function ($m) {
            $m['total_incomes'] = $this->totalIncomes($m);
            $m['total_expenses'] = $this->totalExpenses($m);
            $m['balance'] = $m['total_incomes'] - $m['total_expenses'];
            $m['rdb_net'] = $this->rdbNetForMonth($m['month']);
            $m['saldo_cc'] = $m['balance'] - $m['rdb_net'];

            return $m;
        });
    }

    /**
     * Tudo que entra no ciclo. O reembolso de terceiro é dinheiro que chegou; o
     * que ainda falta receber só conta quando a compra diz que a devolução é certa.
     */
    private function totalIncomes(array $m): float
    {
        return (float) $m['salary']
            + $m['variable_income']->sum('amount')
            + $m['recurring_income']->sum('amount')
            + $m['reimbursements']->sum('amount')
            + $m['third_party_receivable']->where('counted', true)->sum('amount');
    }

    /** Tudo que sai no ciclo, com o gasto variável que ainda não foi lançado. */
    private function totalExpenses(array $m): float
    {
        return (float) $m['card_expenses']->sum('amount')
            + $m['fixed_expenses']->sum('amount')
            + $m['variable_expenses']->sum('amount')
            + $m['variable_estimate'];
    }

    /**
     * A fatura da Caixa de um mês, item a item, juntando o que a API já publicou
     * com o que só existe no cadastro manual — sem contar a mesma compra duas
     * vezes. Serve porque a Caixa demora a publicar, e o lançamento manual
     * antecipa a previsão.
     */
    public function mergedCaixaItems(Carbon $month, CaixaBillService $bills): ?array
    {
        $bill = $bills->tryResolve($month->month, $month->year);

        if ($bill === null) {
            return null;
        }

        $fromDb = $this->cardExpensesForMonth($month)
            ->filter(fn (array $e) => $e['card'] === self::CAIXA_CARD);

        $onlyInDb = $this->caixaEntriesMissingFromApi($fromDb, $bill['transactions'])
            ->map(fn (array $e) => [
                'description' => $e['description'],
                'amount' => (float) $e['amount'],
                'currencyCode' => 'BRL',
                'creditCardMetadata' => [
                    'cardNumber' => null,
                    'purchaseDate' => $e['purchased_at'] ?? null,
                    'installmentNumber' => $e['current_installment'] ?? null,
                    'totalInstallments' => $e['installments'] ?? null,
                ],
                'from_db' => true,
            ])
            ->values();

        return [
            'bill' => $bill['bill'],
            'period' => $bill['period'],
            'total_from_api' => round((float) $bill['bill']['totalAmount'], 2),
            'total_only_in_db' => round($onlyInDb->sum('amount'), 2),
            'total' => round((float) $bill['bill']['totalAmount'] + $onlyInDb->sum('amount'), 2),
            'transactions' => array_merge($bill['transactions'], $onlyInDb->all()),
        ];
    }

    /** Lançamentos do cadastro manual que a API ainda não publicou nesta fatura. */
    private function caixaEntriesMissingFromApi(Collection $fromDb, array $apiTransactions): Collection
    {
        $keys = [];
        $amounts = [];

        foreach ($apiTransactions as $transaction) {
            $meta = $transaction['creditCardMetadata'] ?? [];
            $amount = number_format((float) $transaction['amount'], 2, '.', '');
            $amounts[$amount] = ($amounts[$amount] ?? 0) + 1;

            if (! empty($meta['purchaseDate'])) {
                $key = substr($meta['purchaseDate'], 0, 10).'|'.$amount.'|'.($meta['totalInstallments'] ?: 1);
                $keys[$key] = ($keys[$key] ?? 0) + 1;
            }
        }

        return $fromDb->reject(function (array $entry) use (&$keys, &$amounts) {
            // A API projeta as recorrentes por conta própria, com outra descrição.
            if ($entry['is_recurring'] ?? false) {
                return true;
            }

            // O ajuste é a diferença de uma cobrança que a API já traz inteira.
            if (CreditCardPurchase::isAdjustment($entry['description'])) {
                return true;
            }

            $amount = number_format((float) $entry['amount'], 2, '.', '');
            $key = ($entry['purchased_at'] ?? '').'|'.$amount.'|'.($entry['installments'] ?: 1);

            foreach ([[&$keys, $key], [&$amounts, $amount]] as [$bag, $lookup]) {
                if (($bag[$lookup] ?? 0) > 0) {
                    $bag[$lookup]--;

                    return true;
                }
            }

            return false;
        });
    }

    /**
     * Constrói o saldo acumulado a partir de uma âncora real (conta corrente +
     * caixinhas, lidas da API). O ciclo corrente está parcialmente realizado: a
     * âncora já reflete o que saiu/entrou até hoje, então dele só entra o que ainda
     * falta acontecer. Nos meses futuros, nada aconteceu ainda e vale o balance cheio.
     */
    public function accumulate(Collection $projection, float $anchor, ?bool $salaryCredited = null): Collection
    {
        $today = Carbon::today();
        $running = $anchor;
        $investments = app(InvestmentService::class);
        $boxes = $investments->yieldingBoxes();

        return $projection->map(function (array $month) use (&$running, &$boxes, $today, $salaryCredited, $investments) {
            // Nos dias soltos antes do salário, o ciclo em curso já é o que vai abrir.
            $isCurrentCycle = $today->betweenIncluded($month['period_opens'], $month['period_end']);

            $month['pending'] = $isCurrentCycle
                ? $this->pendingForCycle($month, $today, $salaryCredited)
                : $month['balance'];

            // O ciclo corrente só rende daqui em diante: o que já rendeu está na âncora.
            // Fica de fora do resultado do ciclo, que é o que entra menos o que sai.
            $month['yield'] = $investments->accrue($boxes, $month['period_start']->max($today), $month['period_end']->copy()->addDay());

            $running += $month['pending'] + $month['yield'];
            $month['accumulated'] = $running;

            return $month;
        });
    }

    /** O que ainda falta acontecer no ciclo corrente. */
    private function pendingForCycle(array $month, Carbon $today, ?bool $salaryCredited): float
    {
        // A receita recorrente cai no mesmo crédito do salário — mesma data, mesmo
        // lançamento no extrato. Entra e sai da pendência pela mesma regra.
        $creditedWithSalary = (float) $month['salary']
            + (float) $month['recurring_income']->sum('amount');

        $salary = $this->salaryAlreadyReceived($month, $today, $salaryCredited)
            ? 0.0
            : $creditedWithSalary;

        $incomes = $month['variable_income']
            ->filter(fn ($i) => $this->stillToHappen($i['received_at'], $i['identifier'] ?? null, $today))
            ->sum('amount');

        $reimbursements = $month['reimbursements']
            ->filter(fn ($r) => $this->stillToHappen($r['received_at'], $r['identifier'] ?? null, $today))
            ->sum('amount');

        // A devolução ainda não recebida é sempre futura: o que já chegou virou reembolso.
        $receivable = $month['third_party_receivable']->where('counted', true)->sum('amount');

        $expenses = $month['variable_expenses']
            ->filter(fn ($e) => $this->stillToHappen($e['paid_at'], $e['identifier'] ?? null, $today))
            ->sum('amount');

        // A estimativa já desconta o que foi lançado no ciclo: o resto ainda vai sair.
        return $salary + $incomes + $reimbursements + $receivable - $expenses
            - $month['variable_estimate']
            - $this->unpaidFixedExpenses($month)
            - $this->unpaidCardExpenses($month);
    }

    /**
     * O salário do ciclo já está na âncora? O salário cai no primeiro dia do ciclo,
     * mas o saldo que serve de âncora vem da sincronia diária do Pluggy — no dia em
     * que ele cai, o saldo lido ainda é o de antes. Decidir pela data tira o salário
     * do pendente antes de ele entrar no saldo, e ele some das duas pontas.
     */
    private function salaryAlreadyReceived(array $month, Carbon $today, ?bool $credited): bool
    {
        // Havendo resposta do extrato, ela manda: vem da mesma leitura que a âncora,
        // então as duas nunca discordam sobre o mesmo crédito.
        if ($credited !== null) {
            return $credited;
        }

        // Sem resposta, resta o calendário — mas só a partir do dia seguinte, para
        // que o dia do crédito continue previsto em vez de sumir.
        return $month['period_start']->lt($today);
    }

    /**
     * O lançamento ainda vai acontecer? Data futura, sim. Data passada, não. No dia
     * de hoje, decide a origem: o que veio do extrato (identifier preenchido) já
     * mexeu no saldo real, o que foi cadastrado à mão ainda não.
     */
    private function stillToHappen(mixed $date, ?string $identifier, Carbon $today): bool
    {
        $date = Carbon::parse($date)->startOfDay();

        if (! $date->isSameDay($today)) {
            return $date->gt($today);
        }

        return $identifier === null;
    }

    /** Contas fixas do ciclo que ainda não apareceram no extrato. */
    private function unpaidFixedExpenses(array $month): float
    {
        $paid = $this->paymentsInCycle($month)
            ->pluck('fixedExpense.description')
            ->filter()
            ->unique();

        return (float) $month['fixed_expenses']
            ->reject(fn ($e) => $paid->contains($e['description']))
            ->sum('amount');
    }

    /** Faturas do ciclo que ainda não foram quitadas. */
    private function unpaidCardExpenses(array $month): float
    {
        $paidCards = $this->paymentsInCycle($month)
            ->pluck('creditCard.name')
            ->filter()
            ->unique();

        return (float) $month['card_expenses']
            ->reject(fn ($e) => $paidCards->contains($e['card']))
            ->sum('amount');
    }

    /** Pagamentos identificados no extrato dentro do ciclo do mês. */
    private function paymentsInCycle(array $month): Collection
    {
        return StatementPayment::with('fixedExpense', 'creditCard')
            ->whereBetween('paid_at', BillingPeriod::range($month['month']))
            ->get();
    }

    public function cardExpensesForMonth(Carbon $month): Collection
    {
        return $this->cardExpensesFor($this->chargedPurchases(), $month);
    }

    /**
     * Compras que pesam na fatura: as do titular e as de terceiro, que o banco
     * cobra do titular do mesmo jeito. Só a ignorada fica de fora. A soma dos
     * reembolsos vem junto para a projeção saber quanto de cada parcela já voltou.
     */
    private function chargedPurchases(): Collection
    {
        return CreditCardPurchase::with('creditCard')
            ->charged()
            ->withSum('reimbursements', 'amount')
            ->get();
    }

    private function cardExpensesFor(Collection $purchases, Carbon $month): Collection
    {
        $key = $month->format('Y-m');

        return $purchases->flatMap(function (CreditCardPurchase $purchase) use ($month, $key) {
            if ($purchase->is_recurring) {
                return $this->recurringOccurrences($purchase, $month);
            }

            $occurrences = collect($this->installmentSchedule($purchase))
                ->filter(fn (array $o) => $o['month']->format('Y-m') === $key);

            // A Caixa lança uma parcela por fatura. Nas demais, a fatura "gorda"
            // (ex: agosto cobre jun/2–jul/22) recebe duas cobranças consecutivas.
            if ($purchase->creditCard->name === self::CAIXA_CARD) {
                $occurrences = $occurrences->take(1);
            }

            return $occurrences->map(fn (array $o) => $this->makeExpenseEntry($purchase, $o['installment']));
        })->values();
    }

    /**
     * Recorrente: itera meses de cobrança até ultrapassar o mês alvo. Aqui repetir
     * na mesma fatura é correto — a assinatura é cobrada todo mês, e um ciclo
     * longo abarca duas cobranças.
     */
    private function recurringOccurrences(CreditCardPurchase $purchase, Carbon $month): array
    {
        $card = $purchase->creditCard;
        $purchaseDate = Carbon::parse($purchase->purchased_at);
        $skipMonths = $card->billing_skip_months ?? [];
        $entries = [];

        for ($k = 0; ; $k++) {
            $paymentMonth = $this->resolvePaymentMonth($purchaseDate->copy()->addMonths($k), $card, $skipMonths);

            if ($paymentMonth->gt($month)) {
                return $entries;
            }

            if ($paymentMonth->format('Y-m') === $month->format('Y-m')) {
                $entries[] = $this->makeExpenseEntry($purchase, $k + 1);
            }
        }
    }

    /**
     * Em que mês de pagamento cai cada parcela de uma compra parcelada:
     * [['installment' => n, 'month' => Carbon], ...]. Recorrente não tem fim e
     * não tem calendário.
     *
     * Na Caixa, a parcela é lançada no fechamento, uma por fatura: a 1ª entra na
     * primeira fatura que fecha depois da compra, a 2ª na seguinte. Um mês sem
     * fatura — como julho/2026, em que o vencimento mudou — não acumula duas
     * parcelas, só desloca a sequência. Nos demais cartões, cada parcela segue a
     * própria data de cobrança (compra + N meses).
     */
    public function installmentSchedule(CreditCardPurchase $purchase): array
    {
        return $this->schedules[$purchase] ??= $this->buildSchedule($purchase);
    }

    private function buildSchedule(CreditCardPurchase $purchase): array
    {
        $card = $purchase->creditCard;
        $purchaseDate = Carbon::parse($purchase->purchased_at);
        $installments = max(1, (int) $purchase->installments);
        $schedule = [];

        if ($card->name === self::CAIXA_CARD) {
            foreach ($this->caixaBillCycles($card, $purchaseDate, $installments) as $bill) {
                // Compra feita no dia do fechamento já cai na fatura seguinte.
                if ($bill['closing']->lte($purchaseDate)) {
                    continue;
                }

                $schedule[] = [
                    'installment' => count($schedule) + 1,
                    'month' => $bill['payment_month'],
                    'closing' => $bill['closing'],
                    'due' => $bill['due'],
                ];

                if (count($schedule) === $installments) {
                    break;
                }
            }

            return $schedule;
        }

        $skipMonths = $card->billing_skip_months ?? [];

        for ($n = 0; $n < $installments; $n++) {
            $month = $this->resolvePaymentMonth($purchaseDate->copy()->addMonths($n), $card, $skipMonths);
            $schedule[] = ['installment' => $n + 1, 'month' => $month] + $this->billDates($card, $month);
        }

        return $schedule;
    }

    /**
     * Fechamento e vencimento da fatura paga no mês, pelas regras atuais do
     * cartão: vencimento antes do fechamento significa fatura fechada no mês
     * anterior. Sem dia de vencimento, a fatura vence no fechamento.
     */
    private function billDates(CreditCard $card, Carbon $paymentMonth): array
    {
        $closingDay = (int) $card->closing_day;
        $dueDay = $card->due_day;

        $closing = ($dueDay !== null && $dueDay < $closingDay)
            ? self::dayOf($paymentMonth->copy()->subMonthNoOverflow(), $closingDay)
            : self::dayOf($paymentMonth, $closingDay);

        return [
            'closing' => $closing,
            'due' => $dueDay === null ? $closing->copy() : self::dayOf($paymentMonth, (int) $dueDay),
        ];
    }

    /** O dia do mês, sem transbordar: dia 31 em fevereiro é o último dia dele. */
    private static function dayOf(Carbon $month, int $day): Carbon
    {
        $first = $month->copy()->startOfMonth();

        return $first->day(min($day, $first->daysInMonth));
    }

    /**
     * Parcelas de terceiro do mês que o reembolso ainda não cobriu. Os reembolsos
     * cobrem as parcelas em ordem: R$ 1.012 numa compra de R$ 506 por mês quita a
     * 1ª e a 2ª, e a 3ª em diante segue a receber.
     *
     * Entra como entrada prevista quando a compra conta com a devolução. A
     * parcela pendente — a fatura venceu e o dinheiro não veio — sai, para o
     * saldo projetado não contar com ele, a não ser que a compra peça para mantê-la.
     */
    private function receivablesIn(Collection $cardExpenses, Collection $purchases): Collection
    {
        $byId = $purchases->keyBy('id');
        $today = Carbon::today();

        return $cardExpenses
            ->filter(fn (array $e) => $e['third_party_name'] !== null)
            ->map(function (array $e) use ($byId, $today) {
                $purchase = $byId[$e['purchase_id']];
                $due = collect($this->installmentSchedule($purchase))
                    ->firstWhere('installment', $e['current_installment'])['due'] ?? null;
                $pending = $due !== null && $due->lt($today);

                return [
                    'purchase_id' => $e['purchase_id'],
                    'description' => $e['description'],
                    'third_party_name' => $e['third_party_name'],
                    'installment' => $e['current_installment'],
                    'installments' => $e['installments'],
                    'amount' => $purchase->uncoveredPart($e['current_installment'], (float) $purchase->reimbursements_sum_amount),
                    'pending' => $pending,
                    'counted' => $purchase->expect_reimbursement
                        && (! $pending || $purchase->keep_pending_in_projection),
                ];
            })
            ->filter(fn (array $r) => $r['amount'] > 0)
            ->values();
    }

    /**
     * Reembolsos recebidos no ciclo. Entram na data em que caíram: o dinheiro já
     * está na conta, e a parcela que ele cobre sai na fatura, à parte.
     */
    public function reimbursementsForMonth(Carbon $month): Collection
    {
        return PurchaseReimbursement::with('purchase', 'income')
            ->whereBetween('received_at', BillingPeriod::range($month))
            ->get()
            ->map(fn (PurchaseReimbursement $r) => [
                'description' => 'Reembolso '.($r->purchase->third_party_name ?? 'de terceiro').' — '.$r->purchase->description,
                'amount' => $r->amount,
                'received_at' => $r->received_at->toDateString(),
                'identifier' => $r->income?->identifier,
                'third_party_name' => $r->purchase->third_party_name,
                'purchase_id' => $r->credit_card_purchase_id,
            ])
            ->values();
    }

    /**
     * Quanto do gasto variável estimado ainda vai sair no ciclo. O que já foi
     * lançado — débito e Pix da conta, compra à vista no cartão — sai da
     * estimativa em vez de somar com ela. Ajustes de conta fixa e de salário não
     * são gasto do dia a dia, e parcela e assinatura já estão na projeção.
     */
    private function estimateStillToSpend(float $estimate, Collection $cardExpenses, Collection $variableExpenses): float
    {
        if ($estimate <= 0) {
            return 0.0;
        }

        $registered = $variableExpenses
            ->reject(fn (array $e) => CreditCardPurchase::isAdjustment($e['description']))
            ->sum('amount')
            + $cardExpenses
                ->filter(fn (array $e) => ! $e['is_recurring']
                    && (int) $e['installments'] === 1
                    && $e['third_party_name'] === null
                    && ! CreditCardPurchase::isAdjustment($e['description']))
                ->sum('amount');

        return round(max(0, $estimate - $registered), 2);
    }

    /**
     * Faturas do cartão a partir da compra: data de fechamento e mês de pagamento.
     * Respeita a mudança de fechamento/vencimento (closing_changed_at) e os meses
     * sem fatura (billing_skip_months).
     */
    private function caixaBillCycles(CreditCard $card, Carbon $purchaseDate, int $occurrences): array
    {
        $skip = $card->billing_skip_months ?? [];
        $changedAt = $card->closing_changed_at ? Carbon::parse($card->closing_changed_at) : null;

        $cycles = [];
        $cursor = $purchaseDate->copy()->startOfMonth();
        // Uma volta extra cobre os meses pulados e o deslocamento do vencimento.
        $limit = $occurrences + count($skip) + 2;

        while (count($cycles) < $limit) {
            $usesOld = $changedAt && $cursor->lt($changedAt->copy()->startOfMonth());
            $closingDay = $usesOld ? ($card->old_closing_day ?? $card->closing_day) : $card->closing_day;
            $dueDay = $usesOld ? ($card->old_due_day ?? $card->due_day) : $card->due_day;

            $closing = $cursor->copy()->startOfMonth()->addDays($closingDay - 1);

            // Vencimento antes do fechamento significa pagar no mês seguinte.
            $paymentMonth = ($dueDay !== null && $dueDay < $closingDay)
                ? $cursor->copy()->startOfMonth()->addMonthNoOverflow()
                : $cursor->copy()->startOfMonth();

            if (! in_array($paymentMonth->format('Y-m'), $skip, true)) {
                $cycles[] = [
                    'closing' => $closing,
                    'payment_month' => $paymentMonth,
                    'due' => $dueDay === null ? $closing->copy() : self::dayOf($paymentMonth, $dueDay),
                ];
            }

            $cursor->addMonthNoOverflow();
        }

        return $cycles;
    }

    public function fixedExpensesForMonth(Carbon $month): Collection
    {
        return FixedExpense::where('is_active', true)->get()
            ->filter(function ($e) use ($month) {
                return is_null($e->valid_until) || $month->lte($e->valid_until->endOfMonth());
            })
            ->map(fn ($e) => ['description' => $e->description, 'amount' => $e->amount]);
    }

    private function salaryForMonth(Carbon $month): float
    {
        $salary = Salary::where('effective_from', '<=', $month)
            ->orderByDesc('effective_from')->first();

        return $salary?->amount ?? 0;

    }

    public function variableExpensesForMonth(Carbon $month): Collection
    {
        return VariableExpense::query()
            ->whereBetween('paid_at', BillingPeriod::range($month))
            ->get()
            ->map(fn ($e) => ['description' => $e->description, 'amount' => $e->amount, 'paid_at' => $e->paid_at, 'identifier' => $e->identifier]);
    }

    public function variableIncomesForMonth(Carbon $month): Collection
    {
        // Reembolso entra por reimbursementsForMonth(); transferência entre contas
        // próprias não é receita. A previsão que já foi realizada por créditos do
        // extrato encolhe deles, para o mesmo dinheiro não entrar duas vezes.
        return VariableIncome::query()
            ->income()
            ->whereBetween('received_at', BillingPeriod::range($month))
            ->withSum('realizedBy', 'amount')
            ->get()
            ->map(fn ($i) => [
                'description' => $i->description,
                'amount' => round(max(0, (float) $i->amount - (float) $i->realized_by_sum_amount), 2),
                'received_at' => $i->received_at,
                'identifier' => $i->identifier,
            ])
            ->filter(fn (array $i) => $i['amount'] > 0)
            ->values();
    }

    /**
     * Receitas que se repetem todo ciclo e caem junto do salário, no primeiro dia
     * do período. A vigência é comparada com esse dia de pagamento, e não com o
     * primeiro dia do mês: a gratificação que estreia em 30/09 pertence ao ciclo de
     * outubro, que é justamente o que começa nessa data.
     */
    public function recurringIncomesForMonth(Carbon $month): Collection
    {
        $paymentDay = BillingPeriod::for($month)['start'];

        return RecurringIncome::paidOn($paymentDay)
            ->get()
            ->map(fn ($i) => [
                'description' => $i->description,
                'amount' => $i->amount,
                'received_at' => $paymentDay->toDateString(),
            ])
            ->values();
    }

    public function rdbNetForMonth(Carbon $month): float
    {
        $transactions = InvestmentTransaction::whereBetween('transacted_at', BillingPeriod::range($month))->get();

        $deposits = $transactions->where('type', 'deposit')->sum('amount');
        $withdrawals = $transactions->where('type', 'withdrawal')->sum('amount');

        return (float) ($deposits - $withdrawals);
    }

    /**
     * Resolve o mês de pagamento, avançando para o próximo mês disponível
     * caso o resultado caia num mês pulado (billing_skip_months).
     */
    private function resolvePaymentMonth(Carbon $chargeDate, CreditCard $card, array $skipMonths): Carbon
    {
        $paymentMonth = $this->resolveBillingMonth($chargeDate, $card);

        while (in_array($paymentMonth->format('Y-m'), $skipMonths)) {
            $paymentMonth->addMonth();
        }

        return $paymentMonth;
    }

    private function makeExpenseEntry(CreditCardPurchase $purchase, int $currentInstallment): array
    {
        $card = $purchase->creditCard;

        return [
            'purchase_id' => $purchase->id,
            'description' => $purchase->description,
            'card' => $card->name,
            'color' => $card->color,
            'amount' => $purchase->installmentAmount(),
            'is_recurring' => $purchase->is_recurring,
            'installments' => $purchase->installments,
            'current_installment' => $currentInstallment,
            'third_party_name' => $purchase->third_party_name,
            // Usado para casar com o lançamento equivalente na API do Pluggy.
            'purchased_at' => Carbon::parse($purchase->purchased_at)->toDateString(),
        ];
    }

    private function resolveBillingMonth(Carbon $purchaseDate, CreditCard $card): Carbon
    {
        // Sem histórico de mudança → fórmula simples
        if ($card->old_closing_day === null || $card->closing_changed_at === null) {
            return $this->computePaymentMonth($purchaseDate, $card->closing_day, $card->due_day);
        }

        $changeDate = Carbon::parse($card->closing_changed_at)->startOfDay();

        // Fechamento que seria aplicado pelas regras antigas
        $oldClosingDate = $purchaseDate->day <= $card->old_closing_day
            ? $purchaseDate->copy()->startOfMonth()->setDay($card->old_closing_day)
            : $purchaseDate->copy()->addMonth()->startOfMonth()->setDay($card->old_closing_day);

        // Se o fechamento antigo é estritamente anterior à mudança → regras antigas ainda valem
        if ($oldClosingDate->lt($changeDate)) {
            return $this->computePaymentMonth($purchaseDate, $card->old_closing_day, $card->old_due_day);
        }

        // Fechamento antigo foi cancelado (está na data de mudança ou depois)
        // Primeiro fechamento real sob as novas regras
        $firstNewClosingDate = $changeDate->copy()->startOfMonth()->setDay($card->closing_day);
        if ($firstNewClosingDate->lt($changeDate)) {
            $firstNewClosingDate->addMonth();
        }

        // Compra acumulou até o primeiro fechamento novo
        if ($purchaseDate->lte($firstNewClosingDate)) {
            $closingCycleMonth = $firstNewClosingDate->copy()->startOfMonth();
            // vencimento no mês seguinte ao fechamento (ex: fecha dia 22, vence dia 1)
            if ($card->due_day !== null && $card->due_day < $card->closing_day) {
                return $closingCycleMonth->addMonth();
            }

            return $closingCycleMonth;
        }

        // Compra após o primeiro fechamento novo → regras novas normalmente
        return $this->computePaymentMonth($purchaseDate, $card->closing_day, $card->due_day);
    }

    /**
     * Retorna o mês de pagamento (vencimento) de uma compra dado o dia de fechamento e vencimento.
     * Se due_day < closing_day → vencimento cai no mês seguinte ao fechamento.
     */
    private function computePaymentMonth(Carbon $purchaseDate, int $closingDay, ?int $dueDay): Carbon
    {
        $closingMonth = $purchaseDate->day <= $closingDay
            ? $purchaseDate->copy()->startOfMonth()
            : $purchaseDate->copy()->addMonth()->startOfMonth();

        if ($dueDay !== null && $dueDay < $closingDay) {
            return $closingMonth->addMonth();
        }

        return $closingMonth;
    }
}
