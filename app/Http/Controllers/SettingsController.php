<?php

namespace App\Http\Controllers;

use App\Services\VariableSpendingEstimate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SettingsController extends Controller
{
    public function edit(VariableSpendingEstimate $estimate): View
    {
        return view('settings.edit', [
            'variableEstimate' => $estimate->current(),
            'suggestion' => $estimate->suggestion(),
        ]);
    }

    public function update(Request $request, VariableSpendingEstimate $estimate): RedirectResponse
    {
        $data = $request->validate([
            'variable_spending_estimate' => ['required', 'numeric', 'min:0'],
        ]);

        $estimate->set((float) $data['variable_spending_estimate']);

        return redirect()->route('settings.edit')->with('success', 'Ajustes salvos.');
    }
}
