<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * El token de una aplicación para UN ambiente.
 *
 * Con el token de desarrollo solo se leen los flags de desarrollo
 * (FlagEvaluationController lo comprueba). En la base solo está su hash.
 *
 * @property int $id
 * @property int $application_id
 * @property int $environment_id
 * @property string $token_hash
 * @property int|null $created_by
 * @property Carbon|null $last_used_at
 */
class ApplicationToken extends Model
{
    protected $fillable = ['environment_id', 'token_hash', 'created_by', 'last_used_at'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Application, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    /** @return BelongsTo<Environment, $this> */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    /**
     * Busca un token (comparando hashes) con su aplicación y su ambiente.
     */
    public static function findByToken(string $token): ?self
    {
        return $token === ''
            ? null
            : static::with(['application', 'environment'])->where('token_hash', hash('sha256', $token))->first();
    }
}
