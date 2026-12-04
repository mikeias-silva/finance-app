@extends('layouts.app')

@section('title', 'Ajustes da projeção')

@section('content')
<div class="mb-4">
    <h1 class="h5 fw-semibold mb-0">Ajustes da projeção</h1>
    <p class="text-muted small mb-0 mt-1">Valores que a projeção usa e que não vêm de nenhum lançamento.</p>
</div>

<div class="row g-4">
    <div class="col-lg-6">
        <div class="card">
            <div class="card-body p-4">
                <form action="{{ route('settings.update') }}" method="POST">
                    @csrf
                    @method('PUT')

                    <div class="mb-4">
                        <label for="variable_spending_estimate" class="form-label">Gasto variável estimado por ciclo (R$)</label>
                        <input type="number" id="variable_spending_estimate" name="variable_spending_estimate"
                               class="form-control @error('variable_spending_estimate') is-invalid @enderror"
                               value="{{ old('variable_spending_estimate', $variableEstimate) }}" step="0.01" min="0" required>
                        <div class="form-text">
                            Mercado, combustível, alimentação, lazer. Em cada ciclo, do atual em diante, entra o que
                            falta para chegar a este valor: o que já foi lançado no ciclo — débito, Pix e compra à vista
                            no cartão — sai da estimativa. Zero desliga.
                        </div>
                        @error('variable_spending_estimate')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary px-4"><i class="bi bi-check-lg me-1"></i> Salvar</button>
                        <button type="button" class="btn btn-outline-secondary"
                                onclick="document.getElementById('variable_spending_estimate').value = '{{ number_format($suggestion['average'], 2, '.', '') }}'">
                            Usar a sugestão
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card">
            <div class="card-header">
                Sugestão: média de R$ {{ number_format($suggestion['average'], 2, ',', '.') }} nos últimos {{ $suggestion['cycles']->count() }} ciclos
            </div>
            <div class="card-body p-0">
                <table class="table table-sm mb-0">
                    <thead>
                        <tr>
                            <th class="ps-3">Ciclo</th>
                            <th class="text-end">Cartão à vista</th>
                            <th class="text-end">Débito e Pix</th>
                            <th class="text-end pe-3">Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($suggestion['cycles'] as $cycle)
                            <tr>
                                <td class="ps-3">
                                    {{ ucfirst($cycle['month']->translatedFormat('F/Y')) }}
                                    <span class="d-block text-muted small">{{ $cycle['start']->format('d/m') }} a {{ $cycle['end']->format('d/m') }}</span>
                                </td>
                                <td class="text-end">R$ {{ number_format($cycle['card'], 2, ',', '.') }}</td>
                                <td class="text-end">R$ {{ number_format($cycle['account'], 2, ',', '.') }}</td>
                                <td class="text-end pe-3 fw-medium">R$ {{ number_format($cycle['total'], 2, ',', '.') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection
