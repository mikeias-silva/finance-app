{{--
    Como a compra pesa nos cálculos. $purchase é null na criação.
    De terceiro: o banco cobra de você, então a parcela fica na fatura; o que a
    pessoa devolve entra como reembolso ligado à compra.
--}}
@php
    use App\Models\CreditCardPurchase;

    $treatment = old('treatment', $purchase?->treatment() ?? CreditCardPurchase::TREATMENT_OWN);
    $options = [
        CreditCardPurchase::TREATMENT_OWN => ['Minha', 'Entra na fatura e na projeção.'],
        CreditCardPurchase::TREATMENT_THIRD_PARTY => ['De terceiro', 'Entra na fatura — o banco cobra de você — e o que a pessoa devolve entra como reembolso.'],
        CreditCardPurchase::TREATMENT_IGNORED => ['Ignorar totalmente', 'Não move dinheiro de verdade: fica registrada, fora das faturas e da projeção.'],
    ];
@endphp

<fieldset class="mb-3">
    <legend class="form-label fs-6">Tratamento</legend>
    @foreach($options as $value => [$label, $hint])
        <div class="form-check">
            <input class="form-check-input" type="radio" name="treatment" id="treatment_{{ $value }}"
                   value="{{ $value }}" data-purchase-treatment @checked($treatment === $value)>
            <label class="form-check-label" for="treatment_{{ $value }}">
                {{ $label }}
                <span class="d-block text-muted small">{{ $hint }}</span>
            </label>
        </div>
    @endforeach
    @error('treatment')<div class="text-danger small">{{ $message }}</div>@enderror
</fieldset>

<div class="mb-4 ps-4" data-third-party-fields @if($treatment !== CreditCardPurchase::TREATMENT_THIRD_PARTY) hidden @endif>
    <label for="third_party_name" class="form-label">De quem é a compra</label>
    <input type="text" id="third_party_name" name="third_party_name"
           class="form-control @error('third_party_name') is-invalid @enderror"
           value="{{ old('third_party_name', $purchase?->third_party_name) }}" placeholder="Ex.: Vanilda">
    <div class="form-text">O nome como aparece no Pix de devolução ajuda a reconhecer o reembolso na importação.</div>
    @error('third_party_name')<div class="invalid-feedback">{{ $message }}</div>@enderror

    <div class="form-check mt-2">
        <input class="form-check-input" type="checkbox" value="1" id="expect_reimbursement" name="expect_reimbursement"
               @checked(old('expect_reimbursement', $purchase?->expect_reimbursement ?? false))>
        <label class="form-check-label" for="expect_reimbursement">
            Contar a devolução na projeção
            <span class="d-block text-muted small">As parcelas ainda não devolvidas entram como entrada prevista no mês de cada fatura. Desmarcado, aparecem só como "a receber".</span>
        </label>
    </div>

    <div class="form-check mt-2">
        <input class="form-check-input" type="checkbox" value="1" id="keep_pending_in_projection" name="keep_pending_in_projection"
               @checked(old('keep_pending_in_projection', $purchase?->keep_pending_in_projection ?? false))>
        <label class="form-check-label" for="keep_pending_in_projection">
            Manter pendentes na projeção
            <span class="d-block text-muted small">Parcela pendente é a que já venceu sem a devolução chegar. Por padrão ela sai da projeção, para o saldo não contar com dinheiro que não veio.</span>
        </label>
    </div>
</div>

@push('scripts')
<script>
    document.querySelectorAll('[data-purchase-treatment]').forEach((radio) => {
        radio.addEventListener('change', () => {
            document.querySelector('[data-third-party-fields]').hidden = radio.value !== '{{ CreditCardPurchase::TREATMENT_THIRD_PARTY }}';
        });
    });
</script>
@endpush
