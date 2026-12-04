<?php

return [

    /*
    | Como o nome do titular aparece no extrato. Transferência com esse nome é
    | dele mesmo — o salário chega assim, vindo do banco da folha.
    */
    'owner_names' => [
        'MIKEIAS SILVA GOMES DE AZEVEDO',
    ],

    /*
    | Contas do titular, pelo código do banco (COMPE) que o Pluggy informa em
    | paymentData.payer/receiver.routingNumber.
    |
    | tracked = o saldo dessa conta entra no app. Dinheiro entre duas contas
    | rastreadas só troca de lugar: não é receita nem despesa. Vindo de uma conta
    | própria não rastreada (a corrente da Caixa), é dinheiro novo no app e entra
    | como receita. Banco que não está aqui conta como não rastreado.
    */
    'own_accounts' => [
        ['label' => 'Nubank', 'bank' => '260', 'tracked' => true],
        ['label' => 'Caixa', 'bank' => '104', 'tracked' => false],
    ],

];
