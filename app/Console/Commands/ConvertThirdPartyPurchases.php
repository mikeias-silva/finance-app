<?php

namespace App\Console\Commands;

use App\Models\CreditCardPurchase;
use App\Services\BillingPeriod;
use App\Services\ThirdPartyPurchases;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Revisa as compras marcadas "Não entra nos cálculos" — hoje "ignorar
 * totalmente" — e converte em compra de terceiro as que forem de outra pessoa.
 * Quais são só o titular sabe: nada é convertido sem confirmação.
 */
class ConvertThirdPartyPurchases extends Command
{
    protected $signature = 'purchases:convert-third-party {--dry-run : Só lista, sem perguntar nem gravar}';

    protected $description = 'Converte compras ignoradas em compras de terceiro, uma a uma, com confirmação';

    public function handle(ThirdPartyPurchases $thirdParty): int
    {
        $purchases = CreditCardPurchase::with('creditCard')
            ->where('excluded_from_projection', true)
            ->orderBy('purchased_at')
            ->get();

        if ($purchases->isEmpty()) {
            $this->info('Nenhuma compra ignorada.');

            return self::SUCCESS;
        }

        $this->table(
            ['#', 'Compra', 'Cartão', 'Data', 'Parcelas', 'Total'],
            $purchases->map(fn (CreditCardPurchase $p) => [
                $p->id,
                $p->description,
                $p->creditCard->name,
                Carbon::parse($p->purchased_at)->format('d/m/Y'),
                $p->installments.'x '.$this->money($p->installmentAmount()),
                $this->money((float) $p->total_amount),
            ])
        );

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        // Devolução antiga datada no ciclo atual entraria como dinheiro ainda por
        // vir, por cima do saldo real que já o contém. A véspera do ciclo evita isso.
        $beforeCycle = BillingPeriod::current()['start']->copy()->subDay();
        $converted = 0;

        foreach ($purchases as $purchase) {
            $this->newLine();
            $this->line("<options=bold>{$purchase->description}</> — {$purchase->installments}x {$this->money($purchase->installmentAmount())}");

            if (! $this->confirm('É compra de terceiro? (a parcela volta para a fatura)', false)) {
                $this->line('  mantida como ignorada.');

                continue;
            }

            $name = $this->ask('De quem é?');

            while (blank($name)) {
                $name = $this->ask('O nome é obrigatório. De quem é?');
            }

            $expect = $this->confirm('Contar a devolução das próximas parcelas na projeção?', false);
            $returned = (int) $this->ask('Quantas parcelas a pessoa já devolveu?', '0');
            $returnedOn = $returned > 0
                ? Carbon::parse($this->ask('Em que data (a mais recente)? Use uma data anterior ao ciclo atual.', $beforeCycle->toDateString()))
                : $beforeCycle;

            $thirdParty->convert($purchase, $name, $expect, $returned, $returnedOn);
            $converted++;

            $this->info("  convertida: de {$name}".($returned > 0 ? ", {$returned} parcela(s) já devolvida(s)." : '.'));
        }

        $this->newLine();
        $this->info("✅ {$converted} compra(s) convertida(s).");

        return self::SUCCESS;
    }

    private function money(float $value): string
    {
        return 'R$ '.number_format($value, 2, ',', '.');
    }
}
