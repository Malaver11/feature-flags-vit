<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Un usuario de un sistema conectado que ya consultó sus flags en un ambiente.
 * Lo anota la API (FlagEvaluationController) para poder elegirlo en la lista de
 * "usuarios concretos" de un flag. external_id es su ID en ese sistema.
 *
 * @property int $id
 * @property int $application_id
 * @property int $environment_id
 * @property string $external_id
 * @property string|null $name
 * @property string|null $email
 * @property string|null $role
 * @property Carbon $last_seen_at
 */
class ApplicationUser extends Model
{
    /** Cada cuánto se vuelve a anotar al mismo usuario si sus datos no cambian. */
    public const RECORD_EVERY_MINUTES = 10;

    public $timestamps = false;

    protected $fillable = ['application_id', 'environment_id', 'external_id', 'name', 'email', 'role', 'last_seen_at'];

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime'];
    }

    /**
     * Anota (o actualiza) al usuario que acaba de consultar. Los visitantes sin sesión
     * ("guest") no cuentan. Para no escribir en cada consulta, si sus datos no
     * cambiaron solo se vuelve a anotar cada RECORD_EVERY_MINUTES minutos.
     */
    public static function record(Application $application, Environment $environment, string $userId, ?string $name, ?string $email, ?string $role): void
    {
        if ($userId === 'guest' || $userId === '') {
            return;
        }

        // mb_scrub: un sistema sin mbstring puede cortar un nombre a mitad de una letra.
        $email = $email !== null && $email !== '' ? mb_strtolower(trim(mb_scrub($email))) : null;
        $name = $name !== null && trim($name) !== '' ? trim(mb_scrub($name)) : null;

        $key = 'flags:seen:'.sha1(implode('|', [$application->id, $environment->id, $userId, $name, $email, $role]));
        if (! Cache::add($key, true, now()->addMinutes(self::RECORD_EVERY_MINUTES))) {
            return;
        }

        // Un solo INSERT ... ON CONFLICT: no hace falta leer antes.
        DB::table('application_users')->upsert(
            [[
                'application_id' => $application->id,
                'environment_id' => $environment->id,
                'external_id' => $userId,
                'name' => $name,
                'email' => $email,
                'role' => $role,
                'last_seen_at' => now(),
            ]],
            ['application_id', 'environment_id', 'external_id'],
            ['name', 'email', 'role', 'last_seen_at'],
        );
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
}
