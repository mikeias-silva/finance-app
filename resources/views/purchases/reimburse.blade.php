@extends('layouts.app')

@section('title', 'Confirmar recebimento')

@section('content')
<div class="d-flex align-items-center gap-3 mb-4">
    <a href="{{ route('dashboard3') }}" class="btn btn-sm btn-outline-secondary">
        <i class="bi bi-arrow-left"></i>
    </a>
    <div>
        <h1 class="h5 fw-semibold mb-0">Confirmar recebimento</h1>
        <p class="text-muted small mb-0 mt-1">
            {{ $purchase->third_party_name }} — {{ $purchase->description }}
            ({{ $purchase->installments }}x R$ {{ number_format($purchase->installmentAmount(), 2, ',', '.') }})
        </p>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-7">
        <div class="card">
            <div class="card-body p-4">
                <form action="{{ route('purchases.reimbursements.store', $purchase) }}" method="POST">
                    @csrf
                    <p class="small text-muted">
                        Escolha o crédito da conta que é esta devolução. Ele deixa de contar como receita e cobre as
                        parcelas em aberto, da mais antiga em diante.
                    </p>

                    @error('variable_income_id')<div class="alert alert-danger py-2 small">{{ $message }}</div>@enderror

                    @forelse($credits as $credit)
                        <div class="form-check py-1 border-bottom">
                            <input class="form-check-input" type="radio" name="variable_income_id" id="credit_{{ $credit->id }}"
                                   value="{{ $credit->id }}" @checked((int) old('variable_income_id') === $credit->id)>
                            <label class="form-check-label d-flex justify-content-between gap-3 w-100" for="credit_{{ $credit->id }}">
                                <span>
                                    {{ \Carbon\Carbon::parse($credit->received_at)->format('d/m/Y') }} — {{ $credit->description }}
                                </span>
                                <span class="text-nowrap" style="font-family:'DM Mono', monospace;">R$ {{ number_format($credit->amount, 2, ',', '.') }}</span>
                            </label>
                        </div>
                    @empty
                        <p class="text-muted small mb-0">Nenhum crédito importado da conta desde a compra.</p>
                    @endforelse

                    @if($credits->isNotEmpty())
                        <div class="d-flex gap-2 mt-4">
                            <button type="submit" class="btn btn-primary px-4"><i class="bi bi-check-lg me-1"></i> Confirmar</button>
                            <a href="{{ route('dashboard3') }}" class="btn btn-outline-secondary">Cancelar</a>
                        </div>
                    @endif
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card">
            <div class="card-header">Parcelas</div>
            <ul class="list-group list-group-flush small">
                @foreach($installments as $item)
                    <li @class(['list-group-item d-flex justify-content-between', 'fw-semibold' => $selected === $item['installment']])>
                        <span>{{ $item['installment'] }}/{{ $purchase->installments }} · vence {{ $item['due']->format('d/m/Y') }}</span>
                        <span>
                            {{ $item['label'] }}
                            @if($item['missing'] > 0 && $item['covered'] > 0)
                                · falta R$ {{ number_format($item['missing'], 2, ',', '.') }}
                            @endif
                        </span>
                    </li>
                @endforeach
            </ul>
        </div>
    </div>
</div>
@endsection
