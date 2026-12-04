<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Crédito na conta, previsto à mão ou importado do extrato. O tipo diz como ele
 * entra na projeção: receita soma; reembolso entra pela compra que ele devolve;
 * transferência entre contas próprias não é receita nem despesa.
 */
class VariableIncome extends Model
{
    public const KIND_INCOME = 'income';

    public const KIND_REIMBURSEMENT = 'reimbursement';

    public const KIND_INTERNAL_TRANSFER = 'internal_transfer';

    public const KINDS = [
        self::KIND_INCOME => 'Receita',
        self::KIND_REIMBURSEMENT => 'Reembolso de compra de terceiro',
        self::KIND_INTERNAL_TRANSFER => 'Transferência entre contas próprias',
    ];

    protected $table = 'variable_incomes';

    protected $fillable = ['identifier', 'description', 'amount', 'kind', 'realizes_id', 'received_at'];

    protected $attributes = ['kind' => self::KIND_INCOME];

    public function scopeIncome(Builder $query): void
    {
        $query->where('kind', self::KIND_INCOME);
    }

    public function reimbursement(): HasOne
    {
        return $this->hasOne(PurchaseReimbursement::class);
    }

    /** A receita prevista que este crédito realiza. */
    public function realizes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'realizes_id');
    }

    /** Os créditos que já realizaram esta previsão. */
    public function realizedBy(): HasMany
    {
        return $this->hasMany(self::class, 'realizes_id');
    }
}
