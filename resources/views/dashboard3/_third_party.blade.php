{{--
    Compras de outras pessoas no seu cartão: a parcela sai na sua fatura, e o
    bloco mostra quanto delas já voltou e quanto falta voltar.
--}}
<section class="d3-boxes d3-third" aria-labelledby="d3-third-title">
    <div class="d3-section-head">
        <h2 class="d3-title" id="d3-third-title">Terceiros</h2>
        <a href="{{ route('purchases.index') }}" class="d3-link">Abrir compras</a>
    </div>

    @foreach($thirdParty as $person)
        <h3 class="d3-h d3-third-name">{{ $person['name'] }}</h3>
        <dl class="d3-box-totals">
            <div><dt>Total</dt><dd><x-money :value="$person['total']" /></dd></div>
            <div><dt>Já reembolsado</dt><dd><x-money :value="$person['received']" /></dd></div>
            <div><dt>Falta receber</dt><dd><x-money :value="$person['remaining']" /></dd></div>
        </dl>

        <div class="d3-box-list">
            @foreach($person['purchases'] as $purchase)
                <article class="d3-box">
                    <div class="d3-box-name">
                        <strong>{{ $purchase['description'] }}</strong>
                        <span class="d3-muted">{{ $purchase['installments'] }}x <x-money :value="$purchase['installment_amount']" /> · {{ $purchase['card'] }}</span>
                        @if($purchase['covered_installments'] > 0)
                            <span class="d3-muted">reembolso cobre {{ $purchase['covered_installments'] === 1 ? 'a parcela 1' : 'as parcelas 1 a '.$purchase['covered_installments'] }}</span>
                        @endif
                    </div>
                    <dl class="d3-box-values">
                        <div><dt>Total</dt><dd><x-money :value="$purchase['total']" /></dd></div>
                        <div><dt>Reembolsado</dt><dd><x-money :value="$purchase['received']" /></dd></div>
                        @if($purchase['advanced'] > 0)
                            <div><dt>Adiantado</dt><dd><x-money :value="$purchase['advanced']" /></dd></div>
                        @endif
                        @if($purchase['overdue'] > 0)
                            <div><dt>Em atraso</dt><dd class="negative"><x-money :value="$purchase['overdue']" /></dd></div>
                        @endif
                        <div><dt>Falta receber</dt><dd><x-money :value="$purchase['remaining']" /></dd></div>
                    </dl>
                    <div class="d3-box-cap">
                        @if($purchase['upcoming']->isEmpty())
                            Nenhuma parcela futura a receber.
                        @else
                            Próximas:
                            @foreach($purchase['upcoming'] as $next)
                                <span class="d3-third-next">{{ $next['installment'] }}/{{ $purchase['installments'] }} em {{ $next['month']->translatedFormat('M/y') }}, <x-money :value="$next['amount']" /></span>@if(! $loop->last);@endif
                            @endforeach
                        @endif
                        <span class="d3-row-note">{{ $purchase['expect_reimbursement'] ? 'Devolução conta na projeção.' : 'Devolução fora da projeção, só acompanhada aqui.' }}</span>
                    </div>
                </article>
            @endforeach
        </div>
    @endforeach
</section>
