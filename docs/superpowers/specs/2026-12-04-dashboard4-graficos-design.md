# Dashboard 4 — gráficos do topo redesenhados

Data: 2026-12-04. Tamanho: mudança pequena (só a área dos gráficos; resto da tela igual ao Dashboard 3).

## Intenção

A primeira pergunta que a tela responde é "como está meu saldo hoje e nos próximos
meses". O resto do Dashboard 3 está bom; o que incomoda é a visualização dos gráficos:

- o eixo da linha de saldo diz "Dez", mas o ponto é o saldo de 30/12 (fim do ciclo);
- o gráfico de barras vai de −R$ 40 mil a +R$ 20 mil, dezembro (13º) achata os outros
  meses e a sobra do ciclo tem de ser calculada de cabeça;
- legenda de "prejuízo" aparece sem nenhum ponto negativo.

## Decidido com o usuário

- Cada ponto da linha continua sendo **o saldo no fim do ciclo, antes do salário**.
- Entradas e saídas viram a **opção C**: uma linha por ciclo, receita como trilho,
  saídas empilhadas por origem (faturas, fixos, conta) em % da receita, marca de 100%,
  e à direita "+R$ 725" / "−R$ 1.821". Mostra quanto da receita já está comprometido.
- **Layout 2**: linha de saldo à esquerda, lista de ciclos à direita; no celular,
  empilhado.
- Construir em **rota paralela `/dashboard4`**; `/dashboard3` fica intocado.

## Abordagens consideradas

1. **Rota nova `/dashboard4`** (escolhida) — `Dashboard4Controller` herda o
   `Dashboard3Controller` e troca só a view; views copiadas de `dashboard3/`.
   Compara com dados reais; duplica o script temporariamente.
2. Alterar `/dashboard3` direto — sem duplicação, mas perde a comparação.
3. Biblioteca de gráficos (Chart.js/ECharts) — descartada: a opção C é HTML puro e a
   linha já tem interação própria (clique, arrastar, setas).

## Calls meus (o usuário pode corrigir)

- Eixo da linha: "hoje" + data de fim de cada ciclo (30/12, 28/01…); escala termina
  perto do maior valor; legenda de prejuízo só quando algum ponto é negativo.
- Com horizonte grande, as linhas da lista encolhem para caber na altura do gráfico,
  sem rolagem interna.
- Clicar numa linha da lista seleciona o ciclo, como clicar no gráfico; setas do
  teclado continuam funcionando.
- O bug de sobreposição em terceiros no celular ("R$ 506,0Confirmar recebimento") é
  corrigido só na cópia do dashboard4.
- Sem mudança de backend: o payload já tem receita, grupos e totais por ciclo.
- Stack: Blade + Bootstrap via CDN + JS puro + tokens `--d3-*`. Sem Tailwind/Vite.

## Fora de escopo

Seções abaixo dos gráficos (ciclo selecionado, terceiros, caixinhas, tabela) e
qualquer número calculado — os valores têm de ser idênticos aos do Dashboard 3.
