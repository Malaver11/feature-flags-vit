<?php

namespace App\Http\Controllers;

use App\Exceptions\RolloutOrderException;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Environment;
use App\Models\EnvironmentFeature;
use App\Models\Feature;
use App\Models\User;
use App\Services\FlagChanger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Página de historial de auditoría (Fase 3).
 * No existen acciones de editar ni borrar. "Volver atrás" no toca el registro:
 * cambia el flag y deja una entrada NUEVA que apunta a la que deshace.
 */
class AuditLogController extends Controller
{
    /**
     * GET /audit?application=tienda&user=2&feature=5&environment=production&result=denied&from=2026-10-01&to=2026-10-15
     */
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', AuditLog::class);

        // Validamos los filtros. Todos son opcionales ("nullable").
        $filters = $request->validate([
            'application' => ['nullable', 'string'], // key; también las eliminadas
            'user' => ['nullable', 'integer'],
            'feature' => ['nullable', 'integer'], // id: la key se repite entre aplicaciones
            'environment' => ['nullable', 'string'],
            'result' => ['nullable', 'in:applied,denied'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $user = $request->user();

        $logs = AuditLog::query()
            ->with(['user:id,name,email', 'feature:id,application_id,key,name,archived_at,deleted_at', 'feature.application', 'environment:id,key,name'])
            // when(condición, función): solo aplica el filtro si viene el parámetro.
            ->when($filters['application'] ?? null, fn (Builder $q, $key) => $q->whereHas(
                'feature.application', fn (Builder $app) => $app->withTrashed()->where('key', $key),
            ))
            ->when($filters['user'] ?? null, fn (Builder $q, $id) => $q->where('user_id', $id))
            ->when($filters['feature'] ?? null, fn (Builder $q, $id) => $q->where('feature_id', $id))
            ->when($filters['environment'] ?? null, fn (Builder $q, $key) => $q->whereRelation('environment', 'key', $key))
            ->when($filters['result'] ?? null, fn (Builder $q, $result) => $q->where('result', $result))
            ->when($filters['from'] ?? null, fn (Builder $q, $from) => $q->whereDate('created_at', '>=', $from))
            ->when($filters['to'] ?? null, fn (Builder $q, $to) => $q->whereDate('created_at', '<=', $to))
            ->latest('created_at')
            ->latest('id')
            // Paginación de 15 en 15; withQueryString() mantiene los filtros
            // en los enlaces de "siguiente/anterior".
            ->paginate(15)
            ->withQueryString();

        // Estado actual de los flags de esta página, para saber cuáles se pueden volver atrás.
        $states = EnvironmentFeature::with('environment:id,key')
            ->whereIn('feature_id', $logs->pluck('feature_id'))
            ->whereIn('environment_id', $logs->pluck('environment_id'))
            ->get()
            ->keyBy(fn (EnvironmentFeature $state) => "{$state->feature_id}|{$state->environment_id}");

        $logs->through(function (AuditLog $log) use ($states, $user) {
            $state = $states->get("{$log->feature_id}|{$log->environment_id}");
            $target = $this->revertTarget($log);
            $current = $state && $target ? $state->snapshot($log->feature->application) : null;

            return [
                'id' => $log->id,
                'user' => $log->user->name,
                'feature' => $log->feature->displayName(),
                'feature_key' => $log->feature->key,
                'application' => $log->feature->application->displayName(),
                // Para mostrar "Vendedor" en vez de "seller" en los cambios de roles.
                'role_labels' => (object) $log->feature->application->roles(),
                'environment' => $log->environment->name,
                'result' => $log->result,
                'old_value' => $log->old_value,
                'new_value' => $log->new_value,
                'reason' => $log->reason,
                'ip_address' => $log->ip_address,
                'created_at' => $log->created_at->format('Y-m-d H:i:s'),
                'reverts_id' => $log->reverts_id,
                // Volver atrás: solo si hay algo que cambiar y tu rol puede tocar ese ambiente.
                'current_value' => $current,
                'can_revert' => $current !== null && $current !== $target && $user->can('update', $state),
                // Hubo cambios después de este: volver atrás también los deshace.
                'changed_since' => $current !== null && $current !== $this->flagValue($log->new_value, $log->feature->application),
            ];
        });

        return Inertia::render('audit/Index', [
            'logs' => $logs,
            'filters' => (object) $filters, // (object) para que llegue como {} y no [] si está vacío
            // Opciones para los <select> de filtros
            'options' => [
                // Con las eliminadas: su historial se conserva.
                'applications' => Application::withTrashed()->orderBy('name')->get()
                    ->map(fn (Application $app) => ['key' => $app->key, 'name' => $app->displayName()])
                    ->values(),
                'users' => User::orderBy('name')->get(['id', 'name']),
                // Con los eliminados: su historial también se conserva.
                'features' => Feature::withTrashed()->with('application:id,key,name,deleted_at')->orderBy('name')->get()
                    ->map(fn (Feature $f) => [
                        'id' => $f->id,
                        'name' => "{$f->application->displayName()} · {$f->displayName()}",
                        'application' => $f->application->key,
                    ])
                    ->sortBy('name')->values(),
                'environments' => Environment::orderBy('sort_order')->get(['key', 'name']),
            ],
        ]);
    }

    /**
     * POST /audit/{auditLog}/revert
     * Deja el flag como estaba ANTES de ese cambio, con las mismas reglas que
     * editarlo: permiso del rol sobre el ambiente, motivo y entrada en el historial.
     */
    public function revert(Request $request, AuditLog $auditLog, FlagChanger $changer): RedirectResponse
    {
        $auditLog->load('feature.application', 'environment');
        $target = $this->revertTarget($auditLog);
        abort_if($target === null, 404, 'Este registro no se puede volver atrás.');

        $state = EnvironmentFeature::where('feature_id', $auditLog->feature_id)
            ->where('environment_id', $auditLog->environment_id)
            ->firstOrFail();
        $reason = "Volver atrás (#{$auditLog->id}): ";

        // Igual que al editar: primero queda constancia del intento, luego el 403.
        if ($request->user()->cannot('update', $state)) {
            AuditLog::record($request, $state, AuditLog::RESULT_DENIED,
                oldValue: $state->snapshot($auditLog->feature->application),
                newValue: $target,
                reason: $reason.Str::limit((string) $request->input('reason'), 450),
            );

            abort(403, 'No tienes permiso para cambiar este ambiente.');
        }

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:450'],
        ], [
            'reason.required' => 'Debes indicar el motivo del cambio.',
            'reason.min' => 'El motivo debe tener al menos 5 caracteres.',
        ]);

        try {
            $log = $changer->apply($state, fn () => $target, $request->user(), (string) $request->ip(),
                $reason.$data['reason'], revertsId: $auditLog->id);
        } catch (RolloutOrderException $e) {
            throw ValidationException::withMessages(['reason' => $e->getMessage()]);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['reason' => $e->getMessage().' Vuelve a intentarlo cuando termine.']);
        }

        if ($log === null) {
            throw ValidationException::withMessages(['reason' => 'El flag ya está así: no hay nada que volver atrás.']);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "\"{$auditLog->feature->name}\" en {$auditLog->environment->name} volvió a como estaba antes del cambio #{$auditLog->id}.",
        ]);

        return back();
    }

    /**
     * El estado al que se vuelve (el "antes" del registro), o null si no se puede:
     * intentos rechazados, flags archivados o eliminados y de aplicaciones eliminadas.
     *
     * @return array{enabled: bool, percentage: int, roles: list<string>, users: list<string>}|null
     */
    private function revertTarget(AuditLog $log): ?array
    {
        $application = $log->feature->application;

        if ($log->result !== AuditLog::RESULT_APPLIED || $log->old_value === null || $application->trashed()
            || $log->feature->trashed() || $log->feature->isArchived()) {
            return null;
        }

        return $this->flagValue($log->old_value, $application);
    }

    /**
     * Un valor del historial con la misma forma que EnvironmentFeature::snapshot(),
     * para poder compararlos.
     *
     * @param  array<string, mixed>|null  $value
     * @return array{enabled: bool, percentage: int, roles: list<string>, users: list<string>}|null
     */
    private function flagValue(?array $value, Application $application): ?array
    {
        // Los registros anteriores a los roles o a la lista de usuarios no los traen.
        return $value === null ? null : EnvironmentFeature::normalizeValue($value, $application);
    }
}
