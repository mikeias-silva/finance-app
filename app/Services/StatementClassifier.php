<?php

namespace App\Services;

/**
 * Classifica lançamentos do extrato da conta, tanto do CSV quanto da API do Pluggy.
 * Os padrões são substrings da descrição, então funcionam nos dois formatos
 * ("TIM S A - 02.421.421/0001-11" no CSV, "Transferência enviada|TIM S A" na API).
 */
class StatementClassifier
{
    /**
     * Nomes do titular e contas próprias; sem argumento, vêm de config/finance.php.
     * Passá-los direto deixa o classificador testável sem subir o app.
     */
    public function __construct(
        private ?array $ownerNames = null,
        private ?array $ownAccounts = null,
    ) {}

    /**
     * Gastos fixos identificados no extrato.
     * 'db_description' é o nome exato em fixed_expenses para buscar o valor previsto.
     * null = sem previsão (pagamento de fatura), apenas confirma sem calcular diferença;
     * nesse caso 'credit_card' aponta o cartão cuja fatura foi quitada.
     */
    private array $fixedExpensePatterns = [
        'MUNICIPIO DE PONTA GROSSA' => ['label' => 'IPTU',                   'db_description' => 'IPTU Lote'],
        'BANCO GM S.A' => ['label' => 'Financiamento Onix',     'db_description' => 'Financiamento Onix'],
        'MSS VECTRA LOT SPE LTDA' => ['label' => 'Financiamento Terreno',  'db_description' => 'Financiamento Terreno'],
        'TIM S A' => ['label' => 'Tim',                    'db_description' => 'Tim'],
        'STAR PROTECAO VEICULAR' => ['label' => 'Seguro Onix',            'db_description' => 'Seguro Onix'],
        'BV GARANTIA' => ['label' => 'Condomínio',             'db_description' => 'Condomínio'],
        'CARTOES CAIXA VISA PF' => ['label' => 'Pagamento Cartão Caixa', 'db_description' => null, 'credit_card' => 'Caixa - Visa'],
        'Pagamento de fatura' => ['label' => 'Pagamento Fatura Nubank', 'db_description' => null, 'credit_card' => 'Nubank - Mastercard'],
    ];

    public function matchFixedExpense(string $description): ?array
    {
        foreach ($this->fixedExpensePatterns as $pattern => $config) {
            if (stripos($description, $pattern) !== false) {
                return $config;
            }
        }

        return null;
    }

    /** A descrição traz o nome do titular? É o que identifica o salário no CSV. */
    public function mentionsOwner(string $description): bool
    {
        foreach ($this->ownerNames ??= config('finance.owner_names', []) as $pattern) {
            if (stripos($description, $pattern) !== false) {
                return true;
            }
        }

        return false;
    }

    /** Aplicação/resgate de caixinha (RDB), tratado como investimento, não como despesa. */
    public function isInvestmentMovement(string $description): bool
    {
        return stripos($description, 'RDB') !== false;
    }

    /**
     * Transferência entre contas do próprio titular: pagador e recebedor têm o mesmo
     * documento. Não é receita nem despesa nova — só dinheiro trocando de banco.
     * Mais confiável que o nome na descrição, que a API às vezes omite (é assim que
     * o próprio salário chega: "Transferência Recebida", sem nome).
     */
    public function isOwnTransfer(?array $paymentData): bool
    {
        $payer = $paymentData['payer']['documentNumber']['value'] ?? null;
        $receiver = $paymentData['receiver']['documentNumber']['value'] ?? null;

        if ($payer === null || $receiver === null) {
            return false;
        }

        return $this->onlyDigits($payer) === $this->onlyDigits($receiver);
    }

    /** Lançamento entre o titular e ele mesmo, pelo documento ou pelo nome. */
    public function isFromOwner(array $transaction): bool
    {
        return $this->isOwnTransfer($transaction['paymentData'] ?? null)
            || $this->mentionsOwner($transaction['description'] ?? '');
    }

    /**
     * Transferência entre duas contas próprias rastreadas no app: o dinheiro só
     * troca de lugar. Vinda de conta própria não rastreada, é dinheiro novo e
     * segue como receita. Quem decide é o banco da outra ponta — quem pagou,
     * num crédito; quem recebeu, num débito.
     */
    public function isInternalTransfer(array $transaction): bool
    {
        if (! $this->isFromOwner($transaction)) {
            return false;
        }

        $side = (float) ($transaction['amount'] ?? 0) > 0 ? 'payer' : 'receiver';
        $bank = $transaction['paymentData'][$side]['routingNumber'] ?? null;

        if ($bank === null) {
            return false;
        }

        return collect($this->ownAccounts ??= config('finance.own_accounts', []))
            ->contains(fn (array $account) => $account['tracked']
                && ltrim($this->onlyDigits((string) $account['bank']), '0') === ltrim($this->onlyDigits((string) $bank), '0'));
    }

    private function onlyDigits(string $document): string
    {
        return preg_replace('/\D/', '', $document);
    }
}
