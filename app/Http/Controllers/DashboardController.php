<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Environment;
use App\Models\EnvironmentFeature;
use App\Models\ErrorReport;
use App\Models\Feature;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Dashboard del portal: lo que pide atención, el estado de cada aplicación
 * y la actividad reciente.
 */
class DashboardController extends Controller
{
    /** Sin conectarse desde hace más de esto, el sistema puede estar caído. */
    public const SILENT_AFTER_HOURS = 24;

    /** Horas sin copia de seguridad a partir de las que el Dashboard avisa al Admin. */
    private const BACKUP_STALE_AFTER_HOURS = 36;

    /** Días del gráfico de cambios. */
    public const CHART_DAYS = 30;

    public function __invoke(Request $request): Response
    {
        $environments = Environment::orderBy('sort_order')->get(['id', 'key', 'name']);
        $applications = Application::orderBy('name')->get();

        return Inertia::render('Dashboard', [
            'environments' => $environments->map->only('key', 'name')->values(),
            'alerts' => $this->alerts($request, $applications),
            'applications' => $this->summary($applications, $environments),
            'activity' => $this->activity(),
        ]);
    }

    /**
     * Pendientes de aprobar, sistemas que no se conectan, módulos apagados en producción
     * y flags que el código ya no consulta.
     *
     * @param  Collection<int, Application>  $applications
     * @return array<string, mixed>
     */
    private function alerts(Request $request, Collection $applications): array
    {
        $pending = $applications->where('status', Application::STATUS_PENDING)->values();

        $silent = $applications
            ->where('status', Application::STATUS_APPROVED)
            ->filter(fn (Application $app) => $app->last_seen_at === null
                || $app->last_seen_at->lt(now()->subHours(self::SILENT_AFTER_HOURS)))
            ->values();

        // Módulos (detectados o declarados: "modulo-..." / "module-...") apagados en
        // producción: sus usuarios ven "Función no disponible".
        $modulesOff = EnvironmentFeature::with('feature.application')
            ->where('enabled', false)
            ->whereRelation('environment', 'key', 'production')
            ->whereHas('feature', fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q->where('key', 'like', 'modulo-%')->orWhere('key', 'like', 'module-%'))
                ->whereHas('application', fn (Builder $q) => $q->where('status', Application::STATUS_APPROVED)))
            ->orderByDesc('updated_at')
            ->get();

        // Flags sin uso, agrupados por aplicación: una alerta por aplicación.
        // Los archivados no: archivarlos es justo lo que se espera hacer con ellos.
        $unused = Feature::unused()
            ->active()
            ->whereHas('application', fn (Builder $q) => $q->where('status', Application::STATUS_APPROVED)->whereNull('deleted_at'))
            ->with('application')
            ->orderBy('key')
            ->get()
            ->groupBy('application_id');

        // Flags temporales cuya fecha de caducidad ya llegó (no se apagan solos).
        $expired = Feature::expired()
            ->whereHas('application', fn (Builder $q) => $q->where('status', Application::STATUS_APPROVED)->whereNull('deleted_at'))
            ->with('application')
            ->orderBy('expires_on')
            ->get();

        return [
            'pending' => $pending->map(fn (Application $app) => [
                'key' => $app->key,
                'name' => $app->name,
                'since' => $app->created_at?->diffForHumans(),
                'can_approve' => $request->user()->can('approve', $app),
            ]),
            'silent' => $silent->map(fn (Application $app) => [
                'key' => $app->key,
                'name' => $app->name,
                'last_seen' => $app->last_seen_at?->diffForHumans(),
            ]),
            'modules_off' => $modulesOff->map(fn (EnvironmentFeature $state) => [
                'application_key' => $state->feature->application->key,
                'application' => $state->feature->application->name,
                'name' => $state->feature->name,
                'key' => $state->feature->key,
                'since' => $state->updated_at?->diffForHumans(),
            ]),
            'unused' => $unused->map(fn ($features) => [
                'application_key' => $features->first()->application->key,
                'application' => $features->first()->application->name,
                'flags' => $features->map(fn (Feature $feature) => [
                    'key' => $feature->key,
                    'name' => $feature->name,
                    'last_used' => $feature->last_used_at?->diffForHumans(),
                ])->values(),
            ])->values(),
            'expired' => $expired->map(fn (Feature $feature) => [
                'application_key' => $feature->application->key,
                'application' => $feature->application->name,
                'key' => $feature->key,
                'name' => $feature->name,
                'expires_on' => $feature->expires_on->translatedFormat('j M Y'),
                'ago' => $feature->expires_on->isToday() ? 'hoy' : $feature->expires_on->diffForHumans(),
            ]),
            // Admin y Developer: errores abiertos que se repitieron en las últimas 24 h.
            'errors' => $request->user()->can('viewAll', ErrorReport::class) ? $this->recentErrors() : null,
            // Solo para el Admin: la última copia de seguridad es vieja o no hay ninguna.
            'backup' => $request->user()->role === Role::Admin ? $this->staleBackup() : null,
            'silent_after_hours' => self::SILENT_AFTER_HOURS,
            'unused_after_days' => Feature::UNUSED_AFTER_DAYS,
        ];
    }

    /**
     * null si no hay errores abiertos con actividad en las últimas 24 h.
     *
     * @return array{count: int, portal: int, api: int, manual: int, latest: string}|null
     */
    private function recentErrors(): ?array
    {
        $recent = ErrorReport::open()->where('last_seen_at', '>=', now()->subDay());
        $count = (clone $recent)->count();

        if ($count === 0) {
            return null;
        }

        return [
            'count' => $count,
            'portal' => (clone $recent)->where('source', ErrorReport::SOURCE_PORTAL)->count(),
            'api' => (clone $recent)->where('source', ErrorReport::SOURCE_API)->count(),
            'manual' => (clone $recent)->where('source', ErrorReport::SOURCE_MANUAL)->count(),
            'latest' => (string) (clone $recent)->latest('last_seen_at')->value('message'),
        ];
    }

    /**
     * null si la última copia (flags:backup) tiene menos de BACKUP_STALE_AFTER_HOURS;
     * si no, cuándo se hizo (null dentro = nunca).
     *
     * @return array{last: string|null}|null
     */
    private function staleBackup(): ?array
    {
        $last = collect(File::glob(config('flags.backup.path').'/*.sql.gz'))
            ->map(fn (string $file) => File::lastModified($file))
            ->max();

        if ($last !== null && $last > now()->subHours(self::BACKUP_STALE_AFTER_HOURS)->getTimestamp()) {
            return null;
        }

        return ['last' => $last === null ? null : Carbon::createFromTimestamp($last)->diffForHumans()];
    }

    /**
     * Una tarjeta por aplicación: estado, última conexión, flags encendidos por ambiente
     * y consultas al portal por día (su tráfico).
     *
     * @param  Collection<int, Application>  $applications
     * @param  Collection<int, Environment>  $environments
     * @return array<int, array<string, mixed>>
     */
    private function summary(Collection $applications, Collection $environments): array
    {
        // [application_id][environment_id] => ['on' => n, 'total' => n] en una sola consulta.
        $counts = DB::table('environment_feature')
            ->join('features', 'features.id', '=', 'environment_feature.feature_id')
            ->whereNull('features.deleted_at') // los eliminados ya no se envían
            ->selectRaw('features.application_id, environment_feature.environment_id, count(*) as total, sum(case when environment_feature.enabled then 1 else 0 end) as on_count')
            ->groupBy('features.application_id', 'environment_feature.environment_id')
            ->get()
            ->groupBy('application_id');

        // Consultas al portal por aplicación y día (sumando ambientes), últimos CHART_DAYS días.
        $start = today()->subDays(self::CHART_DAYS - 1);
        $requests = DB::table('application_requests')
            ->where('day', '>=', $start->toDateString())
            ->selectRaw('application_id, day, sum(count) as total')
            ->groupBy('application_id', 'day')
            ->get()
            ->groupBy('application_id');

        return $applications->map(function (Application $app) use ($counts, $environments, $requests, $start) {
            $rows = ($counts[$app->id] ?? collect())->keyBy('environment_id');
            $perDay = ($requests[$app->id] ?? collect())
                ->mapWithKeys(fn ($row) => [Carbon::parse($row->day)->toDateString() => (int) $row->total]);
            $days = collect(range(0, self::CHART_DAYS - 1))->map(function (int $offset) use ($start, $perDay) {
                $day = $start->copy()->addDays($offset);

                return ['label' => $day->translatedFormat('j M'), 'total' => $perDay[$day->toDateString()] ?? 0];
            });

            return [
                'key' => $app->key,
                'name' => $app->name,
                'status' => $app->status,
                'last_seen' => $app->last_seen_at?->diffForHumans(),
                'flags' => (int) ($rows->first()->total ?? 0),
                'environments' => $environments->map(fn (Environment $env) => [
                    'key' => $env->key,
                    'on' => (int) ($rows[$env->id]->on_count ?? 0),
                    'total' => (int) ($rows[$env->id]->total ?? 0),
                ])->values(),
                'requests' => [
                    'period' => $days->sum('total'),
                    'today' => $days->last()['total'],
                    'per_day' => $days->values(),
                ],
            ];
        })->values()->all();
    }

    /**
     * Últimos cambios, rechazados de la semana, ediciones en curso y cambios por día.
     *
     * @return array<string, mixed>
     */
    private function activity(): array
    {
        $recent = AuditLog::with(['user:id,name', 'feature:id,application_id,name,deleted_at', 'feature.application', 'environment:id,name'])
            ->latest('created_at')
            ->latest('id')
            ->limit(6)
            ->get()
            ->map(fn (AuditLog $log) => [
                'id' => $log->id,
                'user' => $log->user->name,
                'feature' => $log->feature->displayName(),
                'application' => $log->feature->application->displayName(),
                'environment' => $log->environment->name,
                'result' => $log->result,
                'from' => $log->old_value['enabled'] ?? null,
                'to' => $log->new_value['enabled'] ?? null,
                'reason' => $log->reason,
                'when' => $log->created_at->diffForHumans(),
            ]);

        $editing = EnvironmentFeature::with(['lockedBy:id,name', 'feature.application', 'environment:id,name'])
            ->whereNotNull('locked_by')
            ->where('locked_until', '>', now())
            ->whereHas('feature') // no los eliminados
            ->get()
            ->map(fn (EnvironmentFeature $state) => [
                'by' => $state->lockedBy?->name,
                'feature' => $state->feature->name,
                'application' => $state->feature->application->name,
                'environment' => $state->environment->name,
            ]);

        // Cambios aplicados por día, con los días sin cambios en 0.
        $start = today()->subDays(self::CHART_DAYS - 1);
        $perDay = AuditLog::query()
            ->where('result', AuditLog::RESULT_APPLIED)
            ->where('created_at', '>=', $start)
            ->selectRaw('date(created_at) as day, count(*) as total')
            ->groupBy('day')
            ->pluck('total', 'day');

        $chart = collect(range(0, self::CHART_DAYS - 1))->map(function (int $offset) use ($start, $perDay) {
            $day = $start->copy()->addDays($offset);

            return [
                'date' => $day->toDateString(),
                'label' => $day->translatedFormat('j M'),
                'total' => (int) ($perDay[$day->toDateString()] ?? 0),
            ];
        });

        return [
            'recent' => $recent,
            'editing' => $editing,
            'denied_week' => AuditLog::where('result', AuditLog::RESULT_DENIED)
                ->where('created_at', '>=', now()->subDays(7))->count(),
            'applied_period' => $chart->sum('total'),
            'per_day' => $chart->values(),
            'chart_days' => self::CHART_DAYS,
        ];
    }
}
