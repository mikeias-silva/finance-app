<?php

namespace Tests\Feature;

use App\Models\CreditCard;
use App\Models\CreditCardPurchase;
use App\Models\PurchaseReimbursement;
use App\Models\VariableIncome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Na tela da receita importada, o titular diz o que o crédito é. A linha fica
 * em variable_incomes — a importação não a recria — e muda de tipo.
 */
class IncomeClassificationTest extends TestCase
{
    use RefreshDatabase;

    private CreditCardPurchase $purchase;

    private VariableIncome $income;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-04');
        $this->purchase = CreditCardPurchase::create([
            'credit_card_id' => CreditCard::create(['name' => 'Caixa - Visa', 'closing_day' => 22, 'due_day' => 1])->id,
            'description' => 'MURILO FISCHER',
            'total_amount' => 5060.00,
            'installments' => 10,
            'purchased_at' => '2026-09-10',
            'third_party_name' => 'Vanilda',
        ]);
        $this->income = VariableIncome::create([
            'description' => 'Transferência Recebida|Vanilda da Silva de Azevedo',
            'amount' => 1012.00,
            'received_at' => '2026-12-04',
            'identifier' => 'pluggy:tx-vanilda',
        ]);
    }

    public function test_marking_a_credit_as_reimbursement_links_it_and_takes_it_out_of_income(): void
    {
        $this->classify(['kind' => 'reimbursement', 'purchase_id' => $this->purchase->id])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(VariableIncome::KIND_REIMBURSEMENT, $this->income->refresh()->kind);
        $this->assertDatabaseHas('purchase_reimbursements', [
            'credit_card_purchase_id' => $this->purchase->id,
            'variable_income_id' => $this->income->id,
            'amount' => 1012.00,
        ]);

        $index = $this->unlocked()->get('/variable-incomes?month=2026-12');
        $this->assertEquals(0, $index->viewData('currentMonthTotal'));
        $index->assertSee('Reembolso · Vanilda');
    }

    public function test_classifying_again_does_not_duplicate_and_turning_back_unlinks(): void
    {
        $this->classify(['kind' => 'reimbursement', 'purchase_id' => $this->purchase->id]);
        $this->classify(['kind' => 'reimbursement', 'purchase_id' => $this->purchase->id]);
        $this->assertSame(1, PurchaseReimbursement::count());

        $this->classify(['kind' => 'income']);

        $this->assertSame(0, PurchaseReimbursement::count());
        $this->assertSame(VariableIncome::KIND_INCOME, $this->income->refresh()->kind);
    }

    public function test_a_reimbursement_needs_the_purchase(): void
    {
        $this->classify(['kind' => 'reimbursement'])->assertSessionHasErrors('purchase_id');
    }

    public function test_a_credit_can_be_marked_as_part_of_a_forecast_income(): void
    {
        $forecast = VariableIncome::create(['description' => 'Freela previsto', 'amount' => 2000.00, 'received_at' => '2026-12-10']);

        $this->classify(['kind' => 'income', 'realizes_id' => $forecast->id]);

        $this->assertSame($forecast->id, $this->income->refresh()->realizes_id);
    }

    public function test_the_edit_page_offers_the_third_party_purchases(): void
    {
        $this->unlocked()->get("/variable-incomes/{$this->income->id}/edit")
            ->assertOk()
            ->assertSee('Reembolso de compra de terceiro')
            ->assertSee('Vanilda — MURILO FISCHER');
    }

    public function test_the_list_shows_the_loose_days_and_the_last_day_of_the_cycle(): void
    {
        // Dezembro/2026 vai de 28/11 (abertura) a 30/12.
        VariableIncome::create(['description' => 'Fim de semana', 'amount' => 10.00, 'received_at' => '2026-11-28']);
        VariableIncome::create(['description' => 'Último dia', 'amount' => 20.00, 'received_at' => '2026-12-30']);
        VariableIncome::create(['description' => 'Já é janeiro', 'amount' => 40.00, 'received_at' => '2026-12-31']);

        $index = $this->unlocked()->get('/variable-incomes?month=2026-12');

        $index->assertSee('Fim de semana')->assertSee('Último dia')->assertDontSee('Já é janeiro');
        // O crédito de 1.012 (receita, ainda não classificado) entra no total.
        $this->assertEquals(1042.00, $index->viewData('currentMonthTotal'));
    }

    private function classify(array $classification)
    {
        return $this->unlocked()->put("/variable-incomes/{$this->income->id}", [
            'description' => $this->income->description,
            'amount' => $this->income->amount,
            'received_at' => '2026-12-04',
        ] + $classification);
    }
}
