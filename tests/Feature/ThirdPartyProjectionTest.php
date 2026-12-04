<?php

namespace Tests\Feature;

use App\Models\CreditCard;
use App\Models\CreditCardPurchase;
use App\Models\PurchaseReimbursement;
use App\Models\Salary;
use App\Models\VariableIncome;
use App\Services\ProjectionService;
use App\Services\ThirdPartyPurchases;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * Compra de outra pessoa no cartão do titular. O caso real: MURILO FISCHER,
 * R$ 5.060 em 10x de R$ 506 na Caixa (parcelas de out/2026 a jul/2027), da
 * Vanilda, que em 04/12/2026 devolveu R$ 1.012 — as parcelas 1 e 2.
 *
 * Hoje é 04/12/2026, no ciclo de dezembro (30/11 a 30/12).
 */
class ThirdPartyProjectionTest extends TestCase
{
    use RefreshDatabase;

    private CreditCard $caixa;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-04');
        $this->caixa = CreditCard::create(['name' => 'Caixa - Visa', 'closing_day' => 22, 'due_day' => 1]);
    }

    public function test_without_reimbursement_the_installment_stays_in_the_bill_and_is_receivable_apart(): void
    {
        $this->murilo();

        $projection = $this->project('2026-10', '2027-08');

        foreach (['2026-10', '2026-12', '2027-01', '2027-07'] as $month) {
            $item = $projection[$month]['card_expenses']->sole();
            $this->assertSame('Vanilda', $item['third_party_name'], $month);
            $this->assertEquals(506.00, $item['amount'], $month);

            $receivable = $projection[$month]['third_party_receivable']->sole();
            $this->assertEquals(506.00, $receivable['amount'], $month);
            $this->assertFalse($receivable['counted'], $month);

            // A devolução não é certa: o mês fica com a saída e sem a entrada.
            $this->assertEquals(0.0, $projection[$month]['total_incomes'], $month);
            $this->assertEquals(-506.00, $projection[$month]['balance'], $month);
        }

        $this->assertTrue($projection['2027-08']['card_expenses']->isEmpty());
    }

    public function test_the_bills_from_january_on_have_the_installment_that_the_ignored_purchase_left_out(): void
    {
        $purchase = $this->murilo(treatment: CreditCardPurchase::TREATMENT_IGNORED);
        $ignored = $this->cardTotals('2027-01', '2027-07');

        $purchase->update(['excluded_from_projection' => false, 'third_party_name' => 'Vanilda']);
        $thirdParty = $this->cardTotals('2027-01', '2027-07');

        foreach ($ignored as $month => $total) {
            $this->assertEquals($total + 506.00, $thirdParty[$month], $month);
        }
    }

    public function test_a_reimbursement_in_advance_is_december_income_and_covers_installments_1_and_2(): void
    {
        $purchase = $this->murilo();
        $this->reimburse($purchase, 1012.00, '2026-12-04', identifier: 'pluggy:tx-vanilda');

        $projection = $this->project('2026-10', '2027-01');
        $december = $projection['2026-12'];

        $this->assertEquals(1012.00, $december['reimbursements']->sum('amount'));
        $this->assertSame('2026-12-04', $december['reimbursements']->sole()['received_at']);
        // Não aparece também como receita genérica.
        $this->assertTrue($december['variable_income']->isEmpty());
        $this->assertEquals(1012.00, $december['total_incomes']);

        $this->assertTrue($projection['2026-10']['third_party_receivable']->isEmpty());
        $this->assertTrue($projection['2026-11']['third_party_receivable']->isEmpty());
        $this->assertEquals(506.00, $december['third_party_receivable']->sole()['amount']);
        $this->assertEquals(506.00, $projection['2027-01']['third_party_receivable']->sole()['amount']);

        // A parcela continua na fatura: cobrir não é tirar da fatura.
        $this->assertEquals(506.00, $projection['2026-10']['card_expenses']->sum('amount'));
    }

    public function test_the_third_party_block_adds_up_the_real_case(): void
    {
        $this->reimburse($this->murilo(), 1012.00, '2026-12-04');

        $vanilda = app(ThirdPartyPurchases::class)->ledger()->sole();
        $purchase = $vanilda['purchases']->sole();

        $this->assertSame('Vanilda', $vanilda['name']);
        $this->assertEquals(5060.00, $vanilda['total']);
        $this->assertEquals(1012.00, $vanilda['received']);
        $this->assertEquals(4048.00, $vanilda['remaining']);
        $this->assertSame(2, $purchase['covered_installments']);
        // Até a fatura de dezembro venceram 3 parcelas; voltaram 2.
        $this->assertEquals(0.0, $purchase['advanced']);
        $this->assertEquals(506.00, $purchase['overdue']);
        $this->assertSame([4, 5, 6], $purchase['upcoming']->pluck('installment')->all());
    }

    public function test_returning_more_than_what_is_due_is_shown_as_advanced(): void
    {
        $this->reimburse($this->murilo(), 2024.00, '2026-12-04');

        $purchase = app(ThirdPartyPurchases::class)->ledger()->sole()['purchases']->sole();

        $this->assertEquals(506.00, $purchase['advanced']);
        $this->assertEquals(0.0, $purchase['overdue']);
        $this->assertSame(5, $purchase['upcoming']->first()['installment']);
    }

    public function test_a_partial_reimbursement_covers_part_of_the_first_open_installment(): void
    {
        $this->reimburse($this->murilo(), 300.00, '2026-11-10');

        $projection = $this->project('2026-10', '2026-11');

        $this->assertEquals(206.00, $projection['2026-10']['third_party_receivable']->sole()['amount']);
        $this->assertEquals(506.00, $projection['2026-11']['third_party_receivable']->sole()['amount']);
        $this->assertEquals(300.00, $projection['2026-11']['reimbursements']->sum('amount'));
    }

    public function test_an_expected_reimbursement_enters_as_income_in_the_month_of_the_installment(): void
    {
        $purchase = $this->murilo(expect: true);
        $this->reimburse($purchase, 1012.00, '2026-12-04');

        $january = $this->project('2027-01')['2027-01'];

        $this->assertEquals(506.00, $january['total_incomes']);
        $this->assertEquals(506.00, $january['total_expenses']);
        $this->assertEquals(0.0, $january['balance']);
    }

    public function test_an_ignored_purchase_is_out_of_everything(): void
    {
        $this->murilo(treatment: CreditCardPurchase::TREATMENT_IGNORED);

        $january = $this->project('2027-01')['2027-01'];

        $this->assertTrue($january['card_expenses']->isEmpty());
        $this->assertTrue($january['third_party_receivable']->isEmpty());
        $this->assertEquals(0.0, $january['balance']);
        $this->assertTrue(app(ThirdPartyPurchases::class)->ledger()->isEmpty());
    }

    public function test_an_imported_reimbursement_is_already_in_the_anchor(): void
    {
        $this->reimburse($this->murilo(), 1012.00, '2026-12-04', identifier: 'pluggy:tx-vanilda');

        $service = new ProjectionService;
        $december = $service->accumulate($this->project('2026-12'), anchor: 0.0, salaryCredited: true)['2026-12'];

        // Fatura de dezembro ainda não paga (-506); o reembolso de hoje veio do
        // extrato, então já está no saldo e não entra de novo no que falta.
        $this->assertEquals(-506.00, $december['pending']);
    }

    public function test_an_internal_transfer_is_not_income(): void
    {
        VariableIncome::create(['description' => 'Transferência Recebida|MIKEIAS', 'amount' => 300.00, 'received_at' => '2026-12-03', 'kind' => VariableIncome::KIND_INTERNAL_TRANSFER]);

        $this->assertTrue($this->project('2026-12')['2026-12']['variable_income']->isEmpty());
    }

    public function test_a_credit_that_realizes_a_forecast_shrinks_it_instead_of_adding(): void
    {
        $forecast = VariableIncome::create(['description' => 'Freela previsto', 'amount' => 1000.00, 'received_at' => '2026-12-10']);
        VariableIncome::create(['description' => 'Transferência Recebida', 'amount' => 404.00, 'received_at' => '2026-12-03', 'identifier' => 'pluggy:a', 'realizes_id' => $forecast->id]);
        VariableIncome::create(['description' => 'Transferência Recebida', 'amount' => 199.30, 'received_at' => '2026-12-03', 'identifier' => 'pluggy:b', 'realizes_id' => $forecast->id]);

        $incomes = $this->project('2026-12')['2026-12']['variable_income'];

        $this->assertEquals(1000.00, $incomes->sum('amount'));
        $this->assertEquals(396.70, $incomes->firstWhere('description', 'Freela previsto')['amount']);
    }

    public function test_a_credit_on_the_weekend_before_the_salary_lands_in_the_cycle_about_to_open(): void
    {
        // 28/11 (sáb) fica entre o fim de novembro (27/11) e o salário de 30/11.
        $this->reimburse($this->murilo(), 1012.00, '2026-11-28');
        VariableIncome::create(['description' => 'Pix', 'amount' => 200.00, 'received_at' => '2026-11-29']);

        $projection = $this->project('2026-11', '2026-12');

        $this->assertEquals(1012.00, $projection['2026-12']['reimbursements']->sum('amount'));
        $this->assertEquals(200.00, $projection['2026-12']['variable_income']->sum('amount'));
        $this->assertTrue($projection['2026-11']['reimbursements']->isEmpty());
    }

    public function test_on_a_loose_day_the_cycle_about_to_open_is_the_current_one(): void
    {
        Carbon::setTestNow('2026-11-28');
        Salary::create(['amount' => 5000.00, 'effective_from' => '2025-01-01']);

        $service = new ProjectionService;
        $cycles = $service->accumulate($this->project('2026-12', '2027-01'), anchor: 0.0, salaryCredited: null);

        // O salário de 30/11 ainda não caiu: está no que falta do ciclo em curso.
        $this->assertEquals(5000.00, $cycles['2026-12']['pending']);
    }

    private function murilo(string $treatment = CreditCardPurchase::TREATMENT_THIRD_PARTY, bool $expect = false): CreditCardPurchase
    {
        return CreditCardPurchase::create([
            'credit_card_id' => $this->caixa->id,
            'description' => 'MURILO FISCHER',
            'total_amount' => 5060.00,
            'installments' => 10,
            // Fecha em 22/09 e vence em 01/10: parcelas de out/2026 a jul/2027.
            'purchased_at' => '2026-09-10',
            'excluded_from_projection' => $treatment === CreditCardPurchase::TREATMENT_IGNORED,
            'third_party_name' => $treatment === CreditCardPurchase::TREATMENT_THIRD_PARTY ? 'Vanilda' : null,
            'expect_reimbursement' => $expect,
        ]);
    }

    private function reimburse(CreditCardPurchase $purchase, float $amount, string $date, ?string $identifier = null): PurchaseReimbursement
    {
        $income = VariableIncome::create([
            'description' => 'Transferência Recebida|Vanilda da Silva de Azevedo',
            'amount' => $amount,
            'received_at' => $date,
            'identifier' => $identifier,
        ]);

        return app(ThirdPartyPurchases::class)->link($income, $purchase);
    }

    private function cardTotals(string $from, string $to): array
    {
        return $this->project($from, $to)->map(fn (array $m) => $m['card_expenses']->sum('amount'))->all();
    }

    private function project(string $from, ?string $to = null): Collection
    {
        return (new ProjectionService)->project(Carbon::parse($from.'-01'), Carbon::parse(($to ?? $from).'-01'));
    }
}
