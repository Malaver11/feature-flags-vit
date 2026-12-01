<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Un ajuste del portal guardado en la base (tabla settings, clave → valor).
 */
class Setting extends Model
{
    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'value'];

    /**
     * El valor guardado, o $default si nunca se guardó.
     */
    public static function get(string $key, ?string $default = null): ?string
    {
        return static::find($key)->value ?? $default;
    }

    public static function put(string $key, ?string $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value]);
    }
}
