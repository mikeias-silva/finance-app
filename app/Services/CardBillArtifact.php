<?php

namespace App\Services;

use Illuminate\Support\Str;

/**
 * Linhas de fatura que não são compra: pagamento, estorno, ajuste, crédito, a
 * devolução do saldo credor, o rotativo e as tarifas do cartão.
 *
 * O sinal não basta. A devolução do saldo credor ("DEVOLUCAO CRED EM CONTA")
 * vem positiva: ela zera um crédito da fatura mandando o dinheiro para a conta
 * corrente — não é gasto. A anuidade entra porque a API informa como data dela
 * o fechamento da fatura, e importá-la criaria uma compra nova a cada ciclo.
 */
class CardBillArtifact
{
    private const PATTERNS = [
        '/FATURA ANTERIOR/',
        '/PGTO/',
        '/PAGAMENTO/',
        '/AJUSTE/',
        '/CASHBACK/',
        '/ESTORNO/',
        '/ANUIDADE/',
        '/DEVOLUCAO/',
        '/CRED(ITO)? EM CONTA/',
        '/\bCREDITO\b/',
    ];

    public static function matches(string $description): bool
    {
        $normalized = Str::upper(Str::ascii($description));

        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $normalized) === 1) {
                return true;
            }
        }

        return false;
    }
}
