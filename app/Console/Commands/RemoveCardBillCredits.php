<?php

namespace App\Console\Commands;

use App\Models\CreditCardPurchase;
use App\Services\CardBillArtifact;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Remove o que a importação da Caixa gravou como compra sem ser compra — a
 * devolução do saldo credor ("DEVOLUCAO CRED EM CONTA"), estornos, créditos.
 * A importação já não grava essas linhas; este comando limpa as antigas, uma a
 * uma, com confirmação.
 */
class RemoveCardBillCredits extends Command
{
    protected $signature = 'purchases:remove-bill-credits {--dry-run : Só lista, sem perguntar nem apagar}';

    protected $description = 'Apaga, com confirmação, compras que são créditos ou estornos da fatura';

    public function handle(): int
    {
        $suspects = CreditCardPurchase::with('creditCard')
            ->orderBy('purchased_at')
            ->get()
            // "Ajuste <assinatura>" é a diferença mensal criada pela importação: é gasto.
            ->filter(fn (CreditCardPurchase $p) => ! CreditCardPurchase::isAdjustment($p->description)
                && CardBillArtifact::matches($p->description));

        if ($suspects->isEmpty()) {
            $this->info('Nenhuma compra com cara de crédito ou estorno.');

            return self::SUCCESS;
        }

        $removed = 0;

        foreach ($suspects as $purchase) {
            $label = sprintf('%s  %s  %dx  R$ %s  (%s)',
                Carbon::parse($purchase->purchased_at)->format('d/m/Y'),
                $purchase->description,
                $purchase->installments,
                number_format((float) $purchase->total_amount, 2, ',', '.'),
                $purchase->creditCard->name,
            );

            if ($this->option('dry-run')) {
                $this->line("  {$label}");

                continue;
            }

            if ($this->confirm("Apagar {$label}?", false)) {
                $purchase->delete();
                $removed++;
            }
        }

        if (! $this->option('dry-run')) {
            $this->info("✅ {$removed} compra(s) apagada(s).");
        }

        return self::SUCCESS;
    }
}
