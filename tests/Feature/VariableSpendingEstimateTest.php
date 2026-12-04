<?php

namespace Tests\Feature;

use App\Models\CreditCard;
use App\Models\CreditCardPurchase;
use App\Models\Setting;
use App\Models\VariableExpense;
use App\Services\ProjectionService;
use App\Services\VariableSpendingEstimate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Os ciclos futuros só têm fixos, parcelas e recorrentes. A estimativa de gasto
 * variável entra no lugar do dia a dia que ainda não foi lançado.
 * Hoje é 04/12/2026, no ciclo de dezembro (30/11 a 30/12).
 */
class VariableSpendingEstimateTest extends TestCase
{
    use RefreshDatabase;

    private CreditCard $card;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-04');
        $this->card = CreditCard::create(['name' => 'Nubank - Mastercard', 'closing_day' => 3, 'due_day' => 10]);
    }

    public function test_what_was_already_spent_in_the_cycle_comes_off_the_estimate(): void
    {
        Setting::put(Setting::VARIABLE_SPENDING_ESTIMATE, 2000);
        VariableExpense::create(['description' => 'Mercado', 'amount' => 300.00, 'paid_at' => '2027-01-05']);
        VariableExpense::create(['description' => 'Ajuste Tim', 'amount' => 40.00, 'paid_at' => '2027-01-05']);
        $this->purchase('Posto', 200.00, '2026-12-20');            // à vista, fatura de janeiro
        $this->purchase('Geladeira', 1200.00, '2026-12-20', 6);    // parcela já está na projeção

        $january = $this->project('2027-01')['2027-01'];

        $this->assertEquals(1500.00, $january['variable_estimate']);
        $this->assertEquals(
            $january['card_expenses']->sum('amount') + 340.00 + 1500.00,
            $january['total_expenses']
        );
    }

    public function test_the_estimate_never_goes_negative_and_skips_closed_cycles(): void
    {
        Setting::put(Setting::VARIABLE_SPENDING_ESTIMATE, 100);
        VariableExpense::create(['description' => 'Mercado', 'amount' => 300.00, 'paid_at' => '2026-12-02']);

        $projection = $this->project('2026-11', '2027-01');

        $this->assertEquals(0.0, $projection['2026-11']['variable_estimate']);
        $this->assertEquals(0.0, $projection['2026-12']['variable_estimate']);
        $this->assertEquals(100.00, $projection['2027-01']['variable_estimate']);
    }

    public function test_without_an_estimate_nothing_changes(): void
    {
        $this->assertEquals(0.0, $this->project('2027-01')['2027-01']['variable_estimate']);
    }

    public function test_the_estimate_still_to_spend_counts_in_what_is_pending_this_cycle(): void
    {
        Setting::put(Setting::VARIABLE_SPENDING_ESTIMATE, 1000);
        VariableExpense::create(['description' => 'Mercado', 'amount' => 250.00, 'paid_at' => '2026-12-02', 'identifier' => 'pluggy:x']);

        $service = new ProjectionService;
        $december = $service->accumulate($this->project('2026-12'), anchor: 0.0, salaryCredited: true)['2026-12'];

        // Os 250 já saíram do saldo real; dos 1000 estimados, faltam 750.
        $this->assertEquals(-750.00, $december['pending']);
    }

    public function test_the_suggestion_averages_the_last_three_closed_cycles(): void
    {
        // Setembro (29/08–29/09), outubro (30/09–29/10), novembro (30/10–27/11).
        VariableExpense::create(['description' => 'Mercado', 'amount' => 600.00, 'paid_at' => '2026-09-10']);
        VariableExpense::create(['description' => 'Mercado', 'amount' => 900.00, 'paid_at' => '2026-10-10']);
        VariableExpense::create(['description' => 'Ajuste Salário', 'amount' => 999.00, 'paid_at' => '2026-10-10']);
        $this->purchase('Restaurante', 300.00, '2026-11-10');
        $this->purchase('Celular', 3000.00, '2026-11-10', 10);
        VariableExpense::create(['description' => 'Mercado', 'amount' => 5000.00, 'paid_at' => '2026-12-02']); // ciclo atual

        $suggestion = app(VariableSpendingEstimate::class)->suggestion();

        $this->assertSame([600.0, 900.0, 300.0], $suggestion['cycles']->pluck('total')->all());
        $this->assertEquals(600.00, $suggestion['average']);
    }

    public function test_the_settings_page_shows_and_saves_the_estimate(): void
    {
        $this->unlocked()->get('/settings')->assertOk()->assertSee('Gasto variável estimado');

        $this->unlocked()->put('/settings', ['variable_spending_estimate' => '1850.50'])->assertRedirect('/settings');

        $this->assertEquals(1850.50, (float) Setting::get(Setting::VARIABLE_SPENDING_ESTIMATE));
    }

    private function purchase(string $description, float $total, string $date, int $installments = 1): void
    {
        CreditCardPurchase::create([
            'credit_card_id' => $this->card->id,
            'description' => $description,
            'total_amount' => $total,
            'installments' => $installments,
            'purchased_at' => $date,
        ]);
    }

    private function project(string $from, ?string $to = null)
    {
        return (new ProjectionService)->project(Carbon::parse($from.'-01'), Carbon::parse(($to ?? $from).'-01'));
    }
}
