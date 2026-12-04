<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Ajuste chave/valor alterado pela tela. */
class Setting extends Model
{
    /** Quanto o titular gasta por ciclo fora de fixos, parcelas e recorrentes. */
    public const VARIABLE_SPENDING_ESTIMATE = 'variable_spending_estimate';

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['key', 'value'];

    public static function get(string $key, mixed $default = null): mixed
    {
        return static::find($key)?->value ?? $default;
    }

    public static function put(string $key, mixed $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value]);
    }
}
