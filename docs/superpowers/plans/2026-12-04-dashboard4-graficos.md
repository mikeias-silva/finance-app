# Dashboard 4 — gráficos do topo — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** `/dashboard4` = Dashboard 3 com a linha de saldo legível e a lista "receita comprometida" (opção C) ao lado dela.

**Architecture:** `Dashboard4Controller extends Dashboard3Controller` e só troca a view. `resources/views/dashboard4/` nasce como cópia de `dashboard3/`; só o palco dos gráficos (`index` + `_script` + `_styles`) muda. Classes CSS continuam `d3-*` (página própria, sem colisão); classes novas usam `d4-*`.

**Tech Stack:** Laravel 13, Blade, Bootstrap 5 via CDN, JS puro + SVG, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-04-dashboard4-graficos-design.md`

## Global Constraints

- Sem Tailwind, Vite, TypeScript, biblioteca de gráfico ou build: só Blade + JS puro dentro de `_script.blade.php`.
- Cores só pelos tokens `--d3-*` já definidos (claro e escuro).
- Números idênticos aos do Dashboard 3 — nenhuma conta nova no PHP.
- `/dashboard3` e seus arquivos não mudam.
- Textos em pt-BR, sentence case, sem caixa-alta em rótulos.
- Testes estendem `Tests\TestCase` e usam `$this->unlocked()`.

## Review Focus

- Ciclo com receita 0 (`committed === null`): linha da lista mostra "sem receita" e o resultado, sem dividir por zero.
- Ciclo com saídas > receita (dez/2026, 110%): barra passa da marca de 100% sem estourar a largura da linha.
- Horizonte 24: lista cabe na altura do gráfico no desktop; linhas encolhem até 16 px, sem rolagem.
- Saldo negativo em algum ciclo: legenda de prejuízo aparece e a escala desce abaixo de zero.
- Celular (390 px): gráfico e lista empilhados; parcelas de terceiros sem texto sobreposto.

---

### Task 1: Rota `/dashboard4` clonada

**Files:**
- Create: `app/Http/Controllers/Dashboard4Controller.php`, `resources/views/dashboard4/*` (cópia de `dashboard3/`), `tests/Feature/Dashboard4Test.php`
- Modify: `routes/web.php` (rota `dashboard4`), `resources/views/layouts/app.blade.php:473` (link "Dashboard 4" depois do 3), `.gitignore` (`.superpowers/`)

**Interfaces:**
- Produces: rota nomeada `dashboard4`; view `dashboard4.index` recebe exatamente os mesmos dados que `dashboard3.index`.
- `Dashboard3Controller` ganha `protected const VIEW = 'dashboard3.index'` usado em `index()`; `Dashboard4Controller` só sobrescreve `VIEW = 'dashboard4.index'` (usar `static::VIEW`).

- [ ] Teste `Dashboard4Test`: `test_it_shows_the_same_payload_as_dashboard_3` (`assertEquals` do `payload` das duas rotas), `test_it_is_linked_in_the_sidebar`, `test_it_requires_the_app_password` (redirect `/login`), `test_the_horizon_stays_within_the_slider_range` (1→3, 99→24).
- [ ] Rodar `php artisan test --filter=Dashboard4Test` → falha (404).
- [ ] Implementar; título da página "Dashboard 4".
- [ ] `php artisan test` → tudo passa. Commit `Dashboard 4: rota paralela clonada do Dashboard 3`.

### Task 2: Linha de saldo legível

**Files:** Modify `resources/views/dashboard4/_script.blade.php` (`drawTide`, `niceScale`, `indexAt`, `showTip`), `index.blade.php` (legenda, título), `_styles.blade.php`.

- [ ] Eixo X: primeiro ponto "hoje"; cada ciclo rotulado por `cycle.end` (dd/mm); ano pequeno embaixo no primeiro ciclo e em cada `Jan`; selecionado em negrito. `monthEvery` continua decidindo quantos rótulos cabem.
- [ ] Escala: o topo do gráfico é `max + 8% da amplitude` (não arredondado para o próximo tick); só ticks ≤ topo são desenhados. Mesma regra para o fundo quando há negativo.
- [ ] Título acima da linha: "Saldo no fim de cada ciclo". Item de legenda "Prejuízo acumulado, abaixo de zero" só visível quando algum valor visível (âncora incluída) é < 0; recalcula ao mudar horizonte.
- [ ] Geometria medida no próprio SVG (`tide.clientWidth`, `tide.getBoundingClientRect().left`), não em `#d3-plots`, porque o layout da Task 3 põe a linha numa coluna. A dica (`#d3-tip`) fica dentro de um wrapper `position: relative` da coluna da linha.
- [ ] Conferir no navegador (desktop e 390 px, claro e escuro): rótulos não colidem com 6, 12 e 24 ciclos.
- [ ] `php artisan test` verde. Commit `Dashboard 4: linha de saldo com data de fim de ciclo e escala justa`.

### Task 3: Lista "receita comprometida" ao lado da linha

**Files:** Modify `resources/views/dashboard4/index.blade.php` (troca `#d3-flow` + `.d3-flow-head` por `<section class="d4-commit">` com título "Quanto da receita já está comprometido", legenda e `<ol id="d4-commit-list">`), `_script.blade.php` (`drawFlow` → `drawCommit`, `drawLegend`), `_styles.blade.php`.

**Interfaces:**
- Consumes: `stack(cycle)` existente, `select(index)`, `visible()`, `money`, `whole`.
- Produces: `drawCommit()` chamado por `drawCharts()`.

- [ ] Layout ≥ 992 px: `.d3-plots` vira grid `minmax(0,1.35fr) minmax(0,1fr)`, gap 32 px, linha à esquerda e lista à direita; abaixo de 992 px, empilhado (linha primeiro).
- [ ] Cada ciclo visível = `<li><button class="d4-row">` com: mês curto (+ano no 1º e em Jan), trilho, resultado `whole(cycle.result)` com sinal (+/−) e cor `positive`/`negative`. Clique chama `select(i)`. Selecionado com fundo `--d3-free` e `aria-current="true"`.
- [ ] Trilho: `ratio = max(1, max(expenses/income) entre visíveis com income > 0)`; a marca de 100% fica em `100/ratio %` da largura, igual em todas as linhas; o cinza da receita vai de 0 até a marca; segmentos de `stack(cycle)` com largura `total/income * 100/ratio %`, na ordem das séries, `title` = "Fatura Caixa - Visa: R$ 4.306,65". Receita 0: sem trilho, texto "sem receita".
- [ ] Altura da linha: no desktop `--d4-row = clamp(16px, (altura do SVG da linha − cabeçalho) / meses, 30px)`; no celular 28 px.
- [ ] Legenda: séries presentes + "Sobra" (swatch `--d3-free`); sem "Entradas".
- [ ] Remover `drawFlow`, `#d3-flow`, `.d3-col` e o handler de pointer no `flow`; dica continua só na linha.
- [ ] Conferir no navegador: dez/2026 passa da marca; horizonte 3, 6, 24; teclado (setas no gráfico continuam selecionando e a lista acompanha).
- [ ] `php artisan test` verde. Commit `Dashboard 4: receita comprometida por ciclo ao lado do saldo`.

### Task 4: Parcelas de terceiros no celular

**Files:** Modify `resources/views/dashboard4/_styles.blade.php` (media query ≤ 767.98 px de `.d3-third-row`).

- [ ] Em 390 px o valor e "Confirmar recebimento" não se sobrepõem (valor ocupa as duas primeiras colunas; ação na terceira, alinhada à direita).
- [ ] Commit `Dashboard 4: parcelas de terceiros sem sobreposição no celular`.

### Task 5: Verificação, push e deploy

- [ ] `php artisan test` + `vendor/bin/pint --test` com saída mostrada.
- [ ] `git push origin master`.
- [ ] Deploy por SFTP em `/srv/finance-app` (memória deploy-via-sftp): conferir por md5 que o servidor bate com o último commit enviado; enviar só os arquivos alterados; `restart php`; abrir `/dashboard4` em produção.
