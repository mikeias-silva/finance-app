<?php

namespace Tests\Feature;

use App\Models\CreditCard;
use App\Models\CreditCardPurchase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Correções de dados que só rodam com a confirmação do titular, item a item. */
class PurchaseDataFixCommandsTest extends TestCase
{
    use RefreshDatabase;

    private CreditCard $card;

    protected function setUp(): void
    {
        parent::setUp();

        // Ciclo de dezembro abre em 30/11: a véspera é 29/11.
        Carbon::setTestNow('2026-12-04');
        $this->card = CreditCard::create(['name' => 'Caixa - Visa', 'closing_day' => 22, 'due_day' => 1]);
    }

    public function test_it_converts_only_what_is_confirmed_and_records_past_returns(): void
    {
        $murilo = $this->purchase('MURILO FISCHER', 5060.00, 10, ignored: true);
        $gift = $this->purchase('PRESENTE', 100.00, 1, ignored: true);

        $this->artisan('purchases:convert-third-party')
            ->expectsConfirmation('É compra de terceiro? (a parcela volta para a fatura)', 'yes')
            ->expectsQuestion('De quem é?', 'Vanilda')
            ->expectsConfirmation('Contar a devolução das próximas parcelas na projeção?', 'no')
            ->expectsQuestion('Quantas parcelas a pessoa já devolveu?', '1')
            ->expectsQuestion('Em que data (a mais recente)? Use uma data anterior ao ciclo atual.', '2026-11-29')
            ->expectsConfirmation('É compra de terceiro? (a parcela volta para a fatura)', 'no')
            ->assertSuccessful();

        $murilo->refresh();
        $this->assertFalse($murilo->excluded_from_projection);
        $this->assertSame('Vanilda', $murilo->third_party_name);
        $this->assertDatabaseHas('purchase_reimbursements', [
            'credit_card_purchase_id' => $murilo->id,
            'variable_income_id' => null,
            'amount' => 506.00,
        ]);
        $this->assertTrue($gift->refresh()->excluded_from_projection);
    }

    public function test_dry_run_only_lists(): void
    {
        $purchase = $this->purchase('MURILO FISCHER', 5060.00, 10, ignored: true);

        $this->artisan('purchases:convert-third-party', ['--dry-run' => true])
            ->expectsOutputToContain('MURILO FISCHER')
            ->assertSuccessful();

        $this->assertTrue($purchase->refresh()->excluded_from_projection);
    }

    public function test_it_removes_only_the_confirmed_bill_credits_and_keeps_adjustments(): void
    {
        $credit = $this->purchase('DEVOLUCAO CRED EM CONTA', 691.72, 1);
        $refund = $this->purchase('ESTORNO PADARIA', 80.00, 1);
        $this->purchase('Ajuste Anthropic', 12.40, 1);
        $this->purchase('MERCADO', 120.00, 1);

        $this->artisan('purchases:remove-bill-credits')
            ->expectsConfirmation('Apagar 04/12/2026  DEVOLUCAO CRED EM CONTA  1x  R$ 691,72  (Caixa - Visa)?', 'yes')
            ->expectsConfirmation('Apagar 04/12/2026  ESTORNO PADARIA  1x  R$ 80,00  (Caixa - Visa)?', 'no')
            ->assertSuccessful();

        $this->assertModelMissing($credit);
        $this->assertModelExists($refund);
        $this->assertSame(3, CreditCardPurchase::count());
    }

    private function purchase(string $description, float $total, int $installments, bool $ignored = false): CreditCardPurchase
    {
        return CreditCardPurchase::create([
            'credit_card_id' => $this->card->id,
            'description' => $description,
            'total_amount' => $total,
            'installments' => $installments,
            'purchased_at' => '2026-12-04',
            'excluded_from_projection' => $ignored,
        ]);
    }
}
