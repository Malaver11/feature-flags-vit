<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\ChangeRequest;
use App\Models\Environment;
use App\Models\EnvironmentFeature;
use App\Services\FlagChanger;
use App\Services\RolloutOrder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * "Pasar de un ambiente a otro" (punto 5): compara dos ambientes de una aplicación
 * (por ejemplo staging → producción) y copia al destino los flags marcados: encendido,
 * porcentaje y roles. La lista de usuarios concretos NO se copia: es de cada ambiente
 * (el usuario 5 de desarrollo puede ser otra persona en producción). Los archivados no salen.
 *
 * - Si tu rol puede cambiar el destino, se aplica al momento (todos o ninguno).
 * - Si solo puede proponer (Developer en producción), se crea una propuesta que
 *   aprueba un Release Manager o Admin (ver ChangeRequestController).
 */
class PromotionController extends Controller
{
    /**
     * GET /promote?app=tienda&from=staging&to=production
     */
    public function show(Request $request): Response
    {
        $environments = Environment::orderBy('sort_order')->get(['id', 'key', 'name']);
        $applications = Application::where('status', Application::STATUS_APPROVED)->orderBy('name')->get();
        $application = $applications->firstWhere('key', $request->query('app')) ?? $applications->first();

        // Por defecto, del penúltimo al último (staging → production).
        $to = $environments->firstWhere('key', $request->query('to')) ?? $environments->last();
        $from = $environments->firstWhere('key', $request->query('from'))
            ?? $environments->where('sort_order', '<', $to?->sort_order)->last()
            ?? $environments->first();

        $user = $request->user();
        $rows = [];

        if ($application && $from && $to && $from->isNot($to)) {
            $states = EnvironmentFeature::with('feature:id,key,name', 'lockedBy:id,name')
                ->whereIn('environment_id', [$from->id, $to->id])
                ->whereHas('feature', fn ($query) => $query->where('application_id', $application->id)->whereNull('archived_at'))
                ->get()
                ->groupBy('feature_id');

            foreach ($states as $pair) {
                $source = $pair->firstWhere('environment_id', $from->id);
                $target = $pair->firstWhere('environment_id', $to->id);
                if (! $source || ! $target) {
                    continue;
                }

                $targetValue = $target->snapshot($application);
                $rows[] = [
                    'key' => $source->feature->key,
                    'name' => $source->feature->name,
                    'source' => self::copied($source, $targetValue, $application),
                    'target' => $targetValue,
                    'locked_by' => $target->isLocked() && ! $target->isLockedBy($user) ? $target->lockedBy?->name : null,
                ];
            }

            usort($rows, fn ($a, $b) => strcmp($a['name'], $b['name']));
        }

        return Inertia::render('flags/Promote', [
            'applications' => $applications->map->only('key', 'name')->values(),
            'application' => $application?->only('key', 'name'),
            'environments' => $environments,
            'from' => $from?->key,
            'to' => $to?->key,
            'rows' => $rows,
            'roleLabels' => (object) ($application?->roles() ?? []),
            // Qué puede hacer tu rol con el destino.
            'mode' => match (true) {
                $to === null => 'none',
                $user->role->canEditEnvironment($to->key) => 'apply',
                $user->role->canProposeEnvironment($to->key) => 'propose',
                default => 'none',
            },
        ]);
    }

    /**
     * POST /promote/{application}/{from}/{to}
     */
    public function store(Request $request, Application $application, Environment $from, Environment $to, FlagChanger $changer): RedirectResponse
    {
        $data = $request->validate([
            'features' => ['required', 'array', 'min:1'],
            'features.*' => ['string'],
            'reason' => ['required', 'string', 'min:5', 'max:450'],
        ], [
            'features.required' => 'Marca al menos un flag.',
            'reason.required' => 'Debes indicar el motivo del cambio.',
            'reason.min' => 'El motivo debe tener al menos 5 caracteres.',
        ]);

        abort_if($from->is($to), 422, 'El origen y el destino son el mismo ambiente.');

        $sources = EnvironmentFeature::with('feature')
            ->where('environment_id', $from->id)
            ->whereHas('feature', fn ($query) => $query->where('application_id', $application->id)
                ->whereIn('key', $data['features'])
                ->whereNull('archived_at'))
            ->get()
            ->keyBy('feature_id');
        $targets = EnvironmentFeature::with('feature', 'environment')
            ->where('environment_id', $to->id)
            ->whereIn('feature_id', $sources->keys())
            ->get();

        // [fila destino, valor del origen] de los que de verdad cambian.
        $changes = $targets
            ->map(fn (EnvironmentFeature $target) => [$target, self::copied($sources[$target->feature_id], $target->snapshot($application), $application)])
            ->reject(fn (array $change) => $change[0]->snapshot($application) === $change[1])
            ->values()
            ->all();

        if ($changes === []) {
            throw ValidationException::withMessages(['features' => "Los marcados ya están igual en {$to->name}."]);
        }

        $user = $request->user();
        $reason = "Copiado de {$from->name}: {$data['reason']}";

        if ($user->role->canEditEnvironment($to->key)) {
            try {
                DB::transaction(function () use ($changes, $changer, $user, $request, $reason) {
                    foreach ($changes as [$target, $value]) {
                        $changer->apply($target, fn () => $value, $user, (string) $request->ip(), $reason);
                    }
                });
            } catch (RuntimeException $e) {
                throw ValidationException::withMessages(['features' => $e->getMessage().' No se copió nada.']);
            }

            Inertia::flash('toast', ['type' => 'success', 'message' => count($changes)." flag(s) copiados de {$from->name} a {$to->name}."]);

            return back();
        }

        if ($user->role->canProposeEnvironment($to->key)) {
            // Encendido por pasos: lo que no se podría aprobar no se propone.
            $blocked = collect($changes)
                ->map(fn (array $change) => RolloutOrder::violation($change[0], $change[0]->snapshot($application), $change[1])
                    ? $change[0]->feature->name.' (falta encenderlo en '.implode(', ', RolloutOrder::missing($change[0])).')'
                    : null)
                ->filter();
            if ($blocked->isNotEmpty()) {
                throw ValidationException::withMessages(['features' => 'No se puede encender en '.$to->name.' saltándose ambientes: '
                    .$blocked->implode(', ').'. No se propuso nada.']);
            }

            $proposal = ChangeRequest::propose($user, (string) $request->ip(), $application, $to, $data['reason'], $changes, $from);

            Inertia::flash('toast', [
                'type' => 'success',
                'message' => "Propuesta #{$proposal->id} enviada: ".count($changes)." flag(s) de {$from->name} a {$to->name}, pendiente de aprobación.",
            ]);

            return back();
        }

        // Igual que al editar: primero queda constancia del intento, luego el 403.
        foreach ($changes as [$target, $value]) {
            AuditLog::record($request, $target, AuditLog::RESULT_DENIED,
                oldValue: $target->snapshot($application),
                newValue: $value,
                reason: Str::limit($reason, 500),
            );
        }

        abort(403, "No tienes permiso para cambiar {$to->name}.");
    }

    /**
     * Lo que queda en el destino al copiar: el valor del origen con las listas de
     * usuarios del destino, encendidos y apagados (cada ambiente tiene las suyas).
     *
     * @param  array{enabled: bool, percentage: int, roles: list<string>, users: list<string>, users_off: list<string>}  $target
     * @return array{enabled: bool, percentage: int, roles: list<string>, users: list<string>, users_off: list<string>}
     */
    private static function copied(EnvironmentFeature $source, array $target, Application $application): array
    {
        return [...$source->snapshot($application), 'users' => $target['users'], 'users_off' => $target['users_off']];
    }
}
