{{--
    Compras de outras pessoas no seu cartão: a parcela sai na sua fatura, e o
    bloco mostra, parcela a parcela, quanto delas já voltou.
--}}
@php use App\Services\ThirdPartyPurchases; @endphp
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

        @foreach($person['purchases'] as $purchase)
            <article class="d3-third-purchase">
                <div class="d3-box-name">
                    <strong>{{ $purchase['description'] }}</strong>
                    <span class="d3-muted">{{ $purchase['installments'] }}x <x-money :value="$purchase['installment_amount']" /> · {{ $purchase['card'] }}</span>
                </div>
                <dl class="d3-box-values">
                    <div><dt>Total</dt><dd><x-money :value="$purchase['total']" /></dd></div>
                    <div><dt>Reembolsado</dt><dd><x-money :value="$purchase['received']" /></dd></div>
                    @if($purchase['advanced'] > 0)
                        <div><dt>Adiantado</dt><dd><x-money :value="$purchase['advanced']" /></dd></div>
                    @endif
                    @if($purchase['pending'] > 0)
                        <div><dt>Pendente</dt><dd class="negative"><x-money :value="$purchase['pending']" /></dd></div>
                    @endif
                    <div><dt>Falta receber</dt><dd><x-money :value="$purchase['remaining']" /></dd></div>
                </dl>
                <p class="d3-row-note">
                    {{ $purchase['expect_reimbursement'] ? 'Devolução prevista conta na projeção' : 'Devolução fora da projeção, só acompanhada aqui' }}{{ $purchase['expect_reimbursement'] && ! $purchase['keep_pending_in_projection'] ? ', menos as pendentes.' : '.' }}
                </p>

                <ol class="d3-third-installments">
                    @foreach($purchase['installments_detail'] as $item)
                        <li class="d3-third-row">
                            <span class="d3-third-n">{{ $item['installment'] }}/{{ $purchase['installments'] }}</span>
                            <span class="d3-status is-{{ $item['status'] }}">{{ $item['label'] }}</span>
                            <span class="d3-third-when">
                                @if($item['confirmed_at'])
                                    Pix de {{ $item['confirmed_at']->format('d/m') }} · {{ \Illuminate\Support\Str::limit($item['confirmed_by'], 48) }}
                                @elseif($item['status'] === ThirdPartyPurchases::STATUS_PENDING)
                                    pendente desde {{ $item['due']->format('d/m') }}
                                @else
                                    fatura vence {{ $item['due']->format('d/m/y') }}
                                @endif
                                @if($item['missing'] > 0 && $item['covered'] > 0)
                                    · recebido <x-money :value="$item['covered']" />, falta <x-money :value="$item['missing']" />
                                @endif
                            </span>
                            <span class="d3-third-amount"><x-money :value="$item['amount']" /></span>
                            <span class="d3-third-action">
                                @if($item['missing'] > 0)
                                    <a href="{{ route('purchases.reimbursements.create', ['purchase' => $purchase['id'], 'installment' => $item['installment']]) }}" class="d3-link">Confirmar recebimento</a>
                                @endif
                            </span>
                        </li>
                    @endforeach
                </ol>
            </article>
        @endforeach
    @endforeach
</section>
