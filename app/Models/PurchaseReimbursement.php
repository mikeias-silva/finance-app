<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseReimbursement extends Model
{
    protected $fillable = ['credit_card_purchase_id', 'variable_income_id', 'amount', 'received_at', 'notes'];

    protected $casts = ['amount' => 'float', 'received_at' => 'date'];

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(CreditCardPurchase::class, 'credit_card_purchase_id');
    }

    public function income(): BelongsTo
    {
        return $this->belongsTo(VariableIncome::class, 'variable_income_id');
    }
}
