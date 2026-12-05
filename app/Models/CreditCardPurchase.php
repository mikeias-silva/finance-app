<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Compra no cartão. Três tratamentos:
 * - do titular: entra na fatura e na projeção;
 * - de terceiro (third_party_name): também entra — o banco cobra do titular —, e
 *   o que o dono devolve chega como reembolso ligado a ela;
 * - ignorada (excluded_from_projection): não move dinheiro de verdade, fica fora
 *   de tudo.
 */
class CreditCardPurchase extends Model
{
    public const TREATMENT_OWN = 'own';

    public const TREATMENT_THIRD_PARTY = 'third_party';

    public const TREATMENT_IGNORED = 'ignored';

    /**
     * Prefixo da diferença mensal de uma assinatura de valor variável. Fica no
     * cartão para cair na fatura em que a cobrança real entrou.
     */
    public const ADJUSTMENT_PREFIX = 'Ajuste ';

    protected $table = 'credit_card_purchases';

    protected $fillable = [
        'credit_card_id', 'description', 'total_amount', 'installments', 'purchased_at',
        'excluded_from_projection', 'third_party_name', 'expect_reimbursement', 'keep_pending_in_projection',
    ];

    protected $casts = [
        'excluded_from_projection' => 'boolean',
        'expect_reimbursement' => 'boolean',
        'keep_pending_in_projection' => 'boolean',
    ];

    public static function isAdjustment(string $description): bool
    {
        return str_starts_with($description, self::ADJUSTMENT_PREFIX);
    }

    public function creditCard(): BelongsTo
    {
        return $this->belongsTo(CreditCard::class, 'credit_card_id');
    }

    public function reimbursements(): HasMany
    {
        return $this->hasMany(PurchaseReimbursement::class);
    }

    /** Compras que pesam na fatura: as do titular e as de terceiro. */
    public function scopeCharged(Builder $query): void
    {
        $query->where('excluded_from_projection', false);
    }

    public function scopeThirdParty(Builder $query): void
    {
        $query->charged()->whereNotNull('third_party_name');
    }

    public function isThirdParty(): bool
    {
        return ! $this->excluded_from_projection && $this->third_party_name !== null;
    }

    public function treatment(): string
    {
        return match (true) {
            $this->excluded_from_projection => self::TREATMENT_IGNORED,
            $this->third_party_name !== null => self::TREATMENT_THIRD_PARTY,
            default => self::TREATMENT_OWN,
        };
    }

    /** Valor de cada cobrança: a parcela, ou a mensalidade cheia da recorrente. */
    public function installmentAmount(): float
    {
        return $this->is_recurring
            ? (float) $this->total_amount
            : round((float) $this->total_amount / max(1, (int) $this->installments), 2);
    }

    /**
     * Quanto da parcela N ainda não voltou, com os reembolsos cobrindo as
     * parcelas em ordem: o que sobra depois das anteriores é desta.
     */
    public function uncoveredPart(int $installment, float $reimbursed): float
    {
        $amount = $this->installmentAmount();
        $covered = min($amount, max(0, $reimbursed - ($installment - 1) * $amount));

        return round($amount - $covered, 2);
    }
}
