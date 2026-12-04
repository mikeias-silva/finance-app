@extends('layouts.app')

@section('title', 'Editar Rendimento')

@section('content')
<div class="d-flex align-items-center gap-3 mb-4">
    <a href="{{ route('variable-incomes.index') }}" class="btn btn-sm btn-outline-secondary">
        <i class="bi bi-arrow-left"></i>
    </a>
    <div>
        <h1 class="h5 fw-semibold mb-0">Editar rendimento variável</h1>
        <p class="text-muted small mb-0 mt-1">{{ $variableIncome->description }}</p>
    </div>
</div>

<div class="row justify-content-center">
    <div class="col-lg-8 col-xl-6">
        <div class="card">
            <div class="card-body p-4">
                <form action="{{ route('variable-incomes.update', $variableIncome) }}" method="POST">
                    @csrf
                    @method('PUT')

                    <div class="mb-3">
                        <label for="description" class="form-label">Descrição</label>
                        <input type="text" id="description" name="description" class="form-control @error('description') is-invalid @enderror" value="{{ old('description', $variableIncome->description) }}" required autofocus>
                        @error('description')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>

                    <div class="mb-3">
                        <label for="amount" class="form-label">Valor (R$)</label>
                        <input type="number" id="amount" name="amount" class="form-control @error('amount') is-invalid @enderror" value="{{ old('amount', $variableIncome->amount) }}" step="0.01" min="0.01" required>
                        @error('amount')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>

                    <div class="mb-4">
                        <label for="received_at" class="form-label">Data do recebimento</label>
                        <input type="date" id="received_at" name="received_at" class="form-control @error('received_at') is-invalid @enderror" value="{{ old('received_at', \Carbon\Carbon::parse($variableIncome->received_at)->format('Y-m-d')) }}" required>
                        @error('received_at')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>

                    @php
                        $kind = old('kind', $variableIncome->kind);
                        $purchaseId = old('purchase_id', $variableIncome->reimbursement?->credit_card_purchase_id);
                    @endphp

                    <div class="mb-3">
                        <label for="kind" class="form-label">O que é este crédito</label>
                        <select id="kind" name="kind" class="form-select @error('kind') is-invalid @enderror" data-income-kind>
                            @foreach($kinds as $value => $label)
                                <option value="{{ $value }}" @selected($kind === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <div class="form-text">Só "Receita" soma nas receitas. Reembolso entra pela compra que ele devolve; transferência entre contas próprias não entra.</div>
                        @error('kind')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>

                    <div class="mb-3" data-kind-field="reimbursement" @if($kind !== 'reimbursement') hidden @endif>
                        <label for="purchase_id" class="form-label">Compra que ele devolve</label>
                        <select id="purchase_id" name="purchase_id" class="form-select @error('purchase_id') is-invalid @enderror">
                            <option value="">Escolha a compra</option>
                            @foreach($thirdPartyPurchases as $purchase)
                                <option value="{{ $purchase->id }}" @selected((int) $purchaseId === $purchase->id)>
                                    {{ $purchase->third_party_name }} — {{ $purchase->description }}
                                    ({{ $purchase->installments }}x R$ {{ number_format($purchase->installmentAmount(), 2, ',', '.') }}, {{ $purchase->creditCard->name }})
                                </option>
                            @endforeach
                        </select>
                        @if($thirdPartyPurchases->isEmpty())
                            <div class="form-text">Nenhuma compra marcada como de terceiro.</div>
                        @endif
                        @error('purchase_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>

                    <div class="mb-4" data-kind-field="income" @if($kind !== 'income') hidden @endif>
                        <label for="realizes_id" class="form-label">Parte de uma receita já prevista <span class="text-muted fw-normal">(opcional)</span></label>
                        <select id="realizes_id" name="realizes_id" class="form-select @error('realizes_id') is-invalid @enderror">
                            <option value="">Não — é receita nova</option>
                            @foreach($forecasts as $forecast)
                                <option value="{{ $forecast->id }}" @selected((int) old('realizes_id', $variableIncome->realizes_id) === $forecast->id)>
                                    {{ \Carbon\Carbon::parse($forecast->received_at)->format('d/m') }} — {{ $forecast->description }} (R$ {{ number_format($forecast->amount, 2, ',', '.') }})
                                </option>
                            @endforeach
                        </select>
                        <div class="form-text">A previsão escolhida encolhe deste valor, para o mesmo dinheiro não contar duas vezes.</div>
                        @error('realizes_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary px-4">
                            <i class="bi bi-check-lg me-1"></i> Salvar
                        </button>
                        <a href="{{ route('variable-incomes.index') }}" class="btn btn-outline-secondary">Cancelar</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
    document.querySelector('[data-income-kind]')?.addEventListener('change', (event) => {
        document.querySelectorAll('[data-kind-field]').forEach((field) => {
            field.hidden = field.dataset.kindField !== event.target.value;
        });
    });
</script>
@endpush
