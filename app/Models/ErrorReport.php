<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * Un error que vio el portal: un fallo interno (source "portal"), una llamada
 * de un sistema conectado que la API rechazó (source "api") o un problema que
 * reportó una persona a mano (source "manual").
 *
 * Los manuales no se agrupan: cada reporte es una fila.
 *
 * Los iguales se agrupan: si ya hay uno ABIERTO con la misma huella (fingerprint),
 * se suma una vez más y se actualiza "última vez" en lugar de crear otra fila.
 * Al marcarlo resuelto, si vuelve a pasar se abre uno nuevo.
 *
 * @property int $id
 * @property string $source
 * @property int|null $status_code
 * @property string $message
 * @property string|null $description
 * @property string|null $exception
 * @property string|null $file
 * @property int|null $line
 * @property string|null $trace
 * @property string|null $method
 * @property string|null $url
 * @property int|null $application_id
 * @property string|null $environment_key
 * @property int|null $user_id
 * @property string|null $ip_address
 * @property string $fingerprint
 * @property int $occurrences
 * @property Carbon $first_seen_at
 * @property Carbon $last_seen_at
 * @property Carbon|null $resolved_at
 * @property int|null $resolved_by
 */
class ErrorReport extends Model
{
    use Prunable;

    public const SOURCE_PORTAL = 'portal';

    public const SOURCE_API = 'api';

    public const SOURCE_MANUAL = 'manual';

    /** Días que se guardan (contando desde la última vez que pasó). */
    public const KEEP_DAYS = 90;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    /**
     * Fallo interno del portal. Se llama desde el manejador de excepciones
     * (bootstrap/app.php) y nunca lanza: si no se puede guardar (p. ej. la base de
     * datos es justo lo que falla), el error sigue yendo al log de Laravel.
     */
    public static function recordException(Throwable $e): void
    {
        rescue(function () use ($e) {
            // En consola (artisan, tareas programadas) no hay petición. Los tests
            // también corren "en consola", pero sus peticiones sí son peticiones.
            $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();
            $file = Str::after($e->getFile(), base_path().DIRECTORY_SEPARATOR);

            self::record([
                'source' => self::SOURCE_PORTAL,
                'status_code' => 500,
                'message' => Str::limit($e->getMessage() ?: class_basename($e), 990),
                'exception' => $e::class,
                'file' => $file,
                'line' => $e->getLine(),
                'trace' => Str::limit(str_replace(base_path().DIRECTORY_SEPARATOR, '', $e->getTraceAsString()), 6000),
                'method' => $request?->method() ?? 'CLI',
                'url' => $request ? Str::limit($request->fullUrl(), 990) : 'Consola (artisan / tareas programadas)',
                'user_id' => $request?->user()?->id,
                'ip_address' => $request?->ip(),
            ], [$e::class, $file, $e->getLine()]);
        }, report: false);
    }

    /**
     * Llamada a la API rechazada (lo registra RecordApiErrors).
     */
    public static function recordApi(Request $request, int $status, string $message, ?Application $application, ?string $environmentKey): void
    {
        rescue(fn () => self::record([
            'source' => self::SOURCE_API,
            'status_code' => $status,
            'message' => Str::limit($message, 990),
            'method' => $request->method(),
            // Sin la query: lleva el id, email y nombre del usuario final.
            'url' => Str::limit($request->url(), 990),
            'application_id' => $application?->id,
            'environment_key' => $environmentKey,
            'ip_address' => $request->ip(),
        ], [$status, $request->route()?->uri() ?? $request->path(), $message, $application->id ?? $request->ip(), $environmentKey]), report: false);
    }

    /**
     * Problema reportado por una persona desde la pantalla "Errores".
     *
     * @param  array{title: string, description: string, application_id?: int|null, environment_key?: string|null, url?: string|null}  $data
     */
    public static function report(User $user, array $data, ?string $ip): self
    {
        return self::query()->forceCreate([
            'source' => self::SOURCE_MANUAL,
            'message' => $data['title'],
            'description' => $data['description'],
            'application_id' => $data['application_id'] ?? null,
            'environment_key' => $data['environment_key'] ?? null,
            'url' => $data['url'] ?? null,
            'user_id' => $user->id,
            'ip_address' => $ip,
            // Huella única: dos reportes de personas nunca se juntan.
            'fingerprint' => hash('sha256', self::SOURCE_MANUAL.'|'.Str::uuid()),
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<mixed>  $identity  lo que hace que dos errores sean "el mismo"
     */
    private static function record(array $data, array $identity): void
    {
        $fingerprint = hash('sha256', $data['source'].'|'.json_encode($identity));

        $open = self::query()->where('fingerprint', $fingerprint)->whereNull('resolved_at')->latest('id')->first();

        if ($open) {
            $open->forceFill([
                'occurrences' => $open->occurrences + 1,
                'last_seen_at' => now(),
                // Los datos de la última vez (URL, usuario, IP) son los que más sirven.
                ...collect($data)->only(['url', 'method', 'user_id', 'ip_address'])->filter()->all(),
            ])->save();

            return;
        }

        self::query()->forceCreate([
            ...$data,
            'fingerprint' => $fingerprint,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
    }

    public function isResolved(): bool
    {
        return $this->resolved_at !== null;
    }

    /**
     * @param  Builder<ErrorReport>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('resolved_at');
    }

    /**
     * Para "php artisan model:prune" (programado en routes/console.php).
     *
     * @return Builder<ErrorReport>
     */
    public function prunable(): Builder
    {
        return static::where('last_seen_at', '<', now()->subDays(self::KEEP_DAYS));
    }

    /** Texto para la pantalla: "Fallo del portal" / "Sistema conectado" / "Reportado por un usuario". */
    public function sourceLabel(): string
    {
        return match ($this->source) {
            self::SOURCE_PORTAL => 'Fallo del portal',
            self::SOURCE_API => 'Sistema conectado',
            default => 'Reportado por un usuario',
        };
    }

    /** @return BelongsTo<Application, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
