<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Environment;
use App\Models\EnvironmentFeature;
use App\Models\Feature;
use App\Models\ScheduledChange;
use App\Services\FlagEvaluator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Cambios programados: encender o apagar flags a una fecha y hora.
 * Programar y cancelar piden el mismo permiso que editar ese ambiente. Los aplica
 * el comando flags:run-scheduled (ver RunScheduledChanges).
 *
 * - Uno solo (la celda), varios flags de un ambiente o un flag en varios ambientes:
 *   los de una misma vez comparten batch_id y se pueden cancelar juntos.
 * - Con "hasta" es un horario ("apagar de 9:00 a 13:00"): por cada celda se crean
 *   dos cambios enlazados (paired_id), el segundo con la acción contraria.
 * - Con aviso, el sistema conectado lo anuncia a sus usuarios antes
 *   (ver FlagEvaluator::notices()).
 */
class ScheduledChangeController extends Controller
{
    /**
     * POST /flags/{application}/{feature}/{environment}/schedule
     */
    public function store(Request $request, Application $application, Feature $feature, Environment $environment, FlagEvaluator $evaluator): RedirectResponse
    {
        $states = EnvironmentFeature::with(['feature', 'environment'])
            ->where('feature_id', $feature->id)
            ->where('environment_id', $environment->id)
            ->get();
        abort_if($states->isEmpty(), 404);

        $data = $this->schedule($request, $application, $states, $evaluator);

        $this->flash($data, "\"{$feature->name}\" se %s en {$environment->name}");

        return back();
    }

    /**
     * POST /flags/{application}/bulk/{environment}/schedule
     * Varios flags de un ambiente (por ejemplo, todo producción por mantenimiento).
     */
    public function storeBulk(Request $request, Application $application, Environment $environment, FlagEvaluator $evaluator): RedirectResponse
    {
        $keys = $request->validate([
            'features' => ['required', 'array', 'min:1'],
            'features.*' => ['string'],
        ], ['features.required' => 'Marca al menos un flag.'])['features'];

        $states = EnvironmentFeature::with(['feature', 'environment'])
            ->where('environment_id', $environment->id)
            ->whereHas('feature', fn ($query) => $query->where('application_id', $application->id)->whereIn('key', $keys))
            ->get();

        $data = $this->schedule($request, $application, $states, $evaluator);

        $this->flash($data, $states->count()." flag(s) se %s en {$environment->name}");

        return back();
    }

    /**
     * POST /flags/{application}/{feature}/environments/schedule
     * Un flag en varios ambientes.
     */
    public function storeEverywhere(Request $request, Application $application, Feature $feature, FlagEvaluator $evaluator): RedirectResponse
    {
        $keys = $request->validate([
            'environments' => ['required', 'array', 'min:1'],
            'environments.*' => ['string'],
        ], ['environments.required' => 'Marca al menos un ambiente.'])['environments'];

        $states = EnvironmentFeature::with(['feature', 'environment'])
            ->where('feature_id', $feature->id)
            ->whereHas('environment', fn ($query) => $query->whereIn('key', $keys))
            ->get()
            // En orden de ambientes: los cambios de la misma hora se aplican así
            // (Desarrollo -> Pruebas -> Producción) y cumplen el encendido por pasos.
            ->sortBy('environment.sort_order')
            ->values();

        $data = $this->schedule($request, $application, $states, $evaluator);

        $this->flash($data, "\"{$feature->name}\" se %s en: ".$states->map(fn ($state) => $state->environment->name)->implode(', '));

        return back();
    }

    /**
     * DELETE /scheduled-changes/{scheduledChange}?group=1
     * Cancela ese cambio (y su pareja, si es un horario). Con group=1, todos los que
     * se programaron a la vez con él.
     */
    public function destroy(Request $request, ScheduledChange $scheduledChange, FlagEvaluator $evaluator): RedirectResponse
    {
        $scheduledChange->load('state.environment', 'state.feature');
        abort_unless($request->user()->can('update', $scheduledChange->state), 403, 'No tienes permiso para cambiar este ambiente.');
        abort_if($scheduledChange->status !== ScheduledChange::STATUS_PENDING, 409, 'Ese cambio ya no está pendiente.');

        $changes = ScheduledChange::pending()
            ->with('state.environment', 'state.feature')
            ->when(
                $request->boolean('group') && $scheduledChange->batch_id,
                fn ($query) => $query->where('batch_id', $scheduledChange->batch_id),
                fn ($query) => $query->whereKey(array_filter([$scheduledChange->id, $scheduledChange->paired_id])),
            )
            ->get();

        // Del grupo, solo los de ambientes que este usuario puede cambiar.
        $changes = $changes->filter(fn (ScheduledChange $change) => $request->user()->can('update', $change->state));

        foreach ($changes as $change) {
            $change->forceFill(['status' => ScheduledChange::STATUS_CANCELLED, 'cancelled_by' => $request->user()->id])->save();
        }

        foreach ($changes->map->state->unique('id') as $state) {
            $evaluator->forget($state->feature->application_id, $state->environment->key);
        }

        $cells = $changes->pluck('environment_feature_id')->unique()->count();
        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $cells > 1
                ? "Cancelados los cambios programados de {$cells} flags o ambientes."
                : "Cambio programado de \"{$scheduledChange->state->feature->name}\" cancelado.",
        ]);

        return back();
    }

    /**
     * Comprueba el permiso sobre TODAS las filas (si falta en alguna, no se programa
     * nada y queda constancia), valida y crea los cambios, uno o dos por fila.
     *
     * @param  Collection<int, EnvironmentFeature>  $states  con feature y environment cargados
     * @return array<string, mixed> los datos validados
     */
    private function schedule(Request $request, Application $application, Collection $states, FlagEvaluator $evaluator): array
    {
        // Un flag archivado no se cambia, tampoco más tarde.
        $archived = $states->filter(fn (EnvironmentFeature $state) => $state->feature->isArchived());
        if ($archived->isNotEmpty()) {
            throw ValidationException::withMessages([
                'reason' => 'Archivado (restáuralo para cambiarlo): '.$archived->map(fn ($state) => $state->feature->name)->unique()->implode(', ').'.',
            ]);
        }

        // Igual que al editar: primero queda constancia del intento, luego el 403.
        $denied = $states->reject(fn (EnvironmentFeature $state) => $request->user()->can('update', $state));
        if ($denied->isNotEmpty()) {
            foreach ($denied as $state) {
                $oldValue = $state->snapshot($application);
                AuditLog::record($request, $state, AuditLog::RESULT_DENIED,
                    oldValue: $oldValue,
                    newValue: [...$oldValue, 'enabled' => $request->boolean('enabled')],
                    reason: 'Programar: '.Str::limit((string) $request->input('reason'), 450),
                );
            }

            abort(403, 'No tienes permiso para cambiar '.$denied->map(fn ($state) => $state->environment->name)->unique()->implode(', ').'.');
        }

        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            // Solo al encender; vacío = el que tenga.
            'percentage' => ['nullable', 'integer', 'min:1', 'max:100'],
            // El navegador la manda con su zona horaria (ISO 8601).
            'run_at' => ['required', 'date', 'after:now'],
            // Fin del horario (opcional): ahí se hace lo contrario.
            'until' => ['nullable', 'date', 'after:run_at'],
            // Horas de antelación del aviso a los usuarios; vacío = sin aviso.
            'notice_hours' => ['nullable', 'integer', 'min:1', 'max:168'],
            'reason' => ['required', 'string', 'min:5', 'max:450'],
        ], [
            'run_at.after' => 'La fecha y hora tienen que ser futuras.',
            'until.after' => '"Hasta" tiene que ser después del inicio.',
            'reason.required' => 'Debes indicar el motivo del cambio.',
            'reason.min' => 'El motivo debe tener al menos 5 caracteres.',
        ]);

        $common = [
            'user_id' => $request->user()->id,
            'notice_hours' => $data['notice_hours'] ?? null,
            'batch_id' => (string) Str::uuid(),
            'reason' => $data['reason'],
            'ip_address' => (string) $request->ip(),
        ];

        DB::transaction(function () use ($states, $data, $common) {
            foreach ($states as $state) {
                $start = $state->scheduledChanges()->create([
                    ...$common,
                    'enabled' => $data['enabled'],
                    'percentage' => $data['enabled'] ? ($data['percentage'] ?? null) : null,
                    'run_at' => $data['run_at'],
                ]);

                if ($data['until'] ?? null) {
                    // Al volver a encender, conserva el porcentaje que tenga.
                    $end = $state->scheduledChanges()->create([
                        ...$common,
                        'enabled' => ! $data['enabled'],
                        'run_at' => $data['until'],
                        'paired_id' => $start->id,
                    ]);
                    $start->forceFill(['paired_id' => $end->id])->save();
                }
            }
        });

        // El aviso sale en la respuesta de la API: que no espere a que caduque la caché.
        foreach ($states->unique('environment_id') as $state) {
            $evaluator->forget($application->id, $state->environment->key);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  string  $what  con %s para "encenderá(n)" / "apagará(n)"
     */
    private function flash(array $data, string $what): void
    {
        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Programado: '.sprintf($what, $data['enabled'] ? 'encenderá' : 'apagará')
                .(($data['until'] ?? null) ? ' y volverá a como estaba al terminar el horario.' : '.'),
        ]);
    }
}
