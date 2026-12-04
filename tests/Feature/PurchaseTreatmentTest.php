<?php

namespace Tests\Feature;

use App\Models\CreditCard;
use App\Models\CreditCardPurchase;
use App\Services\ProjectionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Os três tratamentos de uma compra: do titular, de terceiro (fica na fatura,
 * com a devolução à parte) e ignorada (registrada, fora de qualquer cálculo).
 */
class PurchaseTreatmentTest extends TestCase
{
    use RefreshDatabase;

    private CreditCard $card;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-06');
        config(['pluggy.items.caixa' => 'item-caixa']);
        $this->card = CreditCard::create(['name' => 'Caixa - Visa', 'closing_day' => 22, 'due_day' => 1]);
    }

    public function test_an_ignored_purchase_stays_out_of_every_bill_while_the_others_stay_in(): void
    {
        $this->purchase('COMPRA PARA TERCEIRO', 5060.00, 10, excluded: true);
        $this->purchase('MERCADO', 300.00, 3);

        $service = app(ProjectionService::class);

        foreach (['2026-12-01', '2027-01-01', '2027-06-01'] as $month) {
            $this->assertNotContains('COMPRA PARA TERCEIRO', $service->cardExpensesForMonth(now()->parse($month))->pluck('description'));
        }

        $this->assertSame(['MERCADO'], $service->cardExpensesForMonth(now()->parse('2026-12-01'))->pluck('description')->all());
    }

    public function test_a_third_party_purchase_stays_in_the_bill(): void
    {
        $this->purchase('MURILO FISCHER', 5060.00, 10)->update(['third_party_name' => 'Vanilda']);

        $december = app(ProjectionService::class)->cardExpensesForMonth(now()->parse('2026-12-01'));

        $this->assertSame(['MURILO FISCHER'], $december->pluck('description')->all());
        $this->assertSame('Vanilda', $december->first()['third_party_name']);
        $this->assertEquals(506.00, $december->first()['amount']);
    }

    public function test_both_are_still_listed_and_marked(): void
    {
        $this->purchase('COMPRA IGNORADA', 100.00, 1, excluded: true);
        $this->purchase('MURILO FISCHER', 5060.00, 10)->update(['third_party_name' => 'Vanilda']);

        $this->unlocked()->get('/purchases')
            ->assertSee('COMPRA IGNORADA')
            ->assertSee('Ignorada')
            ->assertSee('De Vanilda');
    }

    public function test_the_form_switches_between_the_three_treatments(): void
    {
        $purchase = $this->purchase('COMPRA PARA TERCEIRO', 5060.00, 10);
        $fields = [
            'credit_card_id' => $this->card->id,
            'description' => 'COMPRA PARA TERCEIRO',
            'total_amount' => 5060,
            'installments' => 10,
            'purchased_at' => '2026-10-23',
        ];

        $this->unlocked()->put("/purchases/{$purchase->id}", $fields + ['treatment' => 'ignored', 'third_party_name' => 'Vanilda']);
        $purchase->refresh();
        $this->assertTrue($purchase->excluded_from_projection);
        $this->assertNull($purchase->third_party_name);

        $this->unlocked()->put("/purchases/{$purchase->id}", $fields + ['treatment' => 'third_party', 'third_party_name' => ' Vanilda ', 'expect_reimbursement' => '1']);
        $purchase->refresh();
        $this->assertFalse($purchase->excluded_from_projection);
        $this->assertSame('Vanilda', $purchase->third_party_name);
        $this->assertTrue($purchase->expect_reimbursement);

        $this->unlocked()->put("/purchases/{$purchase->id}", $fields);
        $purchase->refresh();
        $this->assertSame(CreditCardPurchase::TREATMENT_OWN, $purchase->treatment());
        $this->assertFalse($purchase->expect_reimbursement);
    }

    public function test_a_third_party_purchase_needs_the_name(): void
    {
        $purchase = $this->purchase('MURILO FISCHER', 5060.00, 10);

        $this->unlocked()->put("/purchases/{$purchase->id}", [
            'credit_card_id' => $this->card->id,
            'description' => 'MURILO FISCHER',
            'total_amount' => 5060,
            'installments' => 10,
            'purchased_at' => '2026-10-23',
            'treatment' => 'third_party',
        ])->assertSessionHasErrors('third_party_name');
    }

    public function test_the_card_import_neither_duplicates_it_nor_clears_the_mark(): void
    {
        $purchase = $this->purchase('compra da mae', 5000.00, 10, excluded: true);
        Http::fake([
            '*/auth' => Http::response(['apiKey' => 'chave-falsa']),
            '*/accounts*' => Http::response(['results' => [['id' => 'acc', 'type' => 'CREDIT', 'currencyCode' => 'BRL']]]),
            '*/items/*' => Http::response(['lastUpdatedAt' => '2026-11-06T12:00:00.000Z']),
            '*/v2/transactions*' => Http::response(['results' => [[
                'id' => 'tx-1',
                'date' => '2026-10-23T12:00:00.000Z',
                'createdAt' => '2026-10-23T12:00:00.000Z',
                'amount' => 500.30,
                'description' => 'COMPRA PARA TERCEIRO',
                'creditCardMetadata' => ['purchaseDate' => '2026-10-23T12:00:00.000Z', 'totalInstallments' => 10],
            ]], 'next' => null]),
        ]);

        $this->artisan('import:pluggy-caixa-card', ['--all' => true])->assertSuccessful();

        $this->assertSame(1, CreditCardPurchase::count());
        $this->assertTrue($purchase->refresh()->excluded_from_projection);
        $this->assertEquals(5003.00, $purchase->total_amount);
    }

    private function purchase(string $description, float $total, int $installments, bool $excluded = false): CreditCardPurchase
    {
        return CreditCardPurchase::create([
            'credit_card_id' => $this->card->id,
            'description' => $description,
            'total_amount' => $total,
            'installments' => $installments,
            'purchased_at' => '2026-10-23',
            'excluded_from_projection' => $excluded,
        ]);
    }
}
