<?php

namespace App\Http\Controllers;

/**
 * Quarta versão da tela inicial: os mesmos dados do Dashboard 3, com os gráficos
 * do topo redesenhados. Só troca a view; a conta continua toda no 3.
 */
class Dashboard4Controller extends Dashboard3Controller
{
    protected const VIEW = 'dashboard4.index';
}
