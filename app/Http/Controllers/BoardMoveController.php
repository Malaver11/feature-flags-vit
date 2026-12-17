<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Exceptions\RolloutOrderException;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\ChangeRequest;
use App\Models\Environment;
use App\Models\EnvironmentFeature;
use App\Models\ScheduledChange;
use App\Models\User;
use App\Notifications\ProposalDecided;
use App\Services\FlagChanger;
use App\Services\FlagEvaluator;
use App\Services\RolloutOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use RuntimeException;

/**
 * Lo que se hace desde el Tablero además de los atajos de siempre (aprobar, rechazar,
 * cancelar, volver atrás, que siguen en sus controladores):
 *
 *  - Propuesto: editarla, aprobarla para una fecha (pasa a Programado).
 *  - Programado: editarlo, aplicarlo ya (pasa a Aplicado).
 *  - Aplicado / Revertido: proponer o programar su vuelta atrás, y rehacer lo revertido.
 *  - Rechazado: volver a proponerla.
 *  - Crear: el catálogo de flags para el formulario "+ Nuevo" (que usa los endpoints
 *    de siempre para proponer o programar).
 *
 * Kanban (Anderson): lo terminado (Aplicado, Rechazado, Revertido) es historia y no se
 * toca. Moverlo crea un cambio nuevo en la columna de destino; la tarjeta original se
 * queda. Cada acción pide el mismo permiso y cumple las mismas reglas (encendido por
 * pasos, motivo, flags archivados) que su equivalente en las otras páginas.
 */
class BoardMoveController extends Controller
{
    // ---------------------------------------------------------------- Propuesto

    /**
     * PATCH /board/proposals/{changeRequest}
     * Editar una propuesta pendiente (quien la hizo o un Admin). Con un solo flag se
     * cambia también el valor; con varios (de "Pasar entre ambientes"), solo el motivo.
     */
    public function updateProposal(Request $request, ChangeRequest $changeRequest): RedirectResponse
    {
        $changeRequest->load('application', 'environment', 'items.state.feature', 'items.state.environment');
        Gate::authorize('update', $changeRequest);
        $application = $changeRequest->application;
        $single = $changeRequest->items->count() === 1;

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'enabled' => [Rule::requiredIf($single), 'boolean'],
            'percentage' => [Rule::requiredIf($single), 'integer', 'min:0', 'max:100'],
            'roles' => ['nullable', 'array'],
            'roles.*' => ['string', Rule::in(array_keys($application->roles()))],
            'roles_mode' => ['nullable', Rule::in(['all', 'only', 'except'])],
            'users' => ['nullable', 'string', 'max:5000'],
            'users_off' => ['nullable', 'string', 'max:5000'],
        ], $this->reasonMessages());

        DB::transaction(function () use ($changeRequest, $data, $single, $application) {
            $locked = ChangeRequest::lockForUpdate()->findOrFail($changeRequest->id);
            if (! $locked->isPending()) {
                throw ValidationException::withMessages(['reason' => 'Esta propuesta ya no está pendiente.']);
            }

            if ($single) {
                $item = $changeRequest->items->first();
                $current = $item->state->snapshot($application);
                $newValue = [
                    'enabled' => (bool) $data['enabled'],
                    'percentage' => (int) $data['percentage'],
                    'roles' => $application->rolesFromForm($data['roles'] ?? [], $data['roles_mode'] ?? 'only'),
                    ...EnvironmentFeature::userListsFromForm($data),
                ];
                if ($newValue === $current) {
                    throw ValidationException::withMessages(['enabled' => 'Así ya está el flag: no habría nada que aprobar.']);
                }
                if ($blocked = RolloutOrder::violation($item->state, $current, $newValue)) {
                    throw ValidationException::withMessages(['enabled' => $blocked]);
                }
                // El "antes" pasa a ser cómo está ahora: lo que verá quien la apruebe.
                $item->forceFill(['old_value' => $current, 'new_value' => $newValue])->save();
            }

            $locked->forceFill(['reason' => $data['reason']])->save();
        });

        $this->toast("Propuesta #{$changeRequest->id} actualizada.");

        return back();
    }

    /**
     * POST /board/proposals/{changeRequest}/schedule
     * Aprobarla para una fecha: se crean los cambios programados a nombre de quien
     * aprueba y la propuesta queda aprobada. Los programados solo encienden, apagan y
     * cambian el porcentaje: si toca roles o usuarios, se aprueba directamente.
     */
    public function scheduleProposal(Request $request, ChangeRequest $changeRequest, FlagEvaluator $evaluator): RedirectResponse
    {
        $changeRequest->load('application', 'environment', 'requester', 'items.state.feature', 'items.state.environment');
        Gate::authorize('decide', $changeRequest);
        $application = $changeRequest->application;

        $data = $request->validate([
            'run_at' => ['required', 'date', 'after:now'],
            'note' => ['nullable', 'string', 'max:500'],
        ], ['run_at.after' => 'La fecha y hora tienen que ser futuras.', 'run_at.required' => 'Elige cuándo se aplica.']);

        foreach ($changeRequest->items as $item) {
            $this->ensureSchedulable($item->state, EnvironmentFeature::normalizeValue($item->new_value, $application), 'run_at');
        }

        $runAt = Carbon::parse($data['run_at']);
        $user = $request->user();

        DB::transaction(function () use ($request, $changeRequest, $data, $runAt, $user, $application) {
            $locked = ChangeRequest::lockForUpdate()->findOrFail($changeRequest->id);
            if (! $locked->isPending()) {
                throw ValidationException::withMessages(['run_at' => 'Esta propuesta ya no está pendiente.']);
            }

            $batch = (string) Str::uuid();
            foreach ($changeRequest->items as $item) {
                $target = EnvironmentFeature::normalizeValue($item->new_value, $application);
                $item->state->scheduledChanges()->create([
                    'user_id' => $user->id,
                    'enabled' => $target['enabled'],
                    'percentage' => $target['enabled'] ? $target['percentage'] : null,
                    'run_at' => $runAt,
                    'batch_id' => $batch,
                    'reason' => Str::limit("Aprobado (#{$changeRequest->id}, propuesto por {$changeRequest->requester->name}): {$changeRequest->reason}", 450),
                    'ip_address' => (string) $request->ip(),
                ]);
            }

            $locked->forceFill([
                'status' => ChangeRequest::STATUS_APPROVED,
                'decided_by' => $user->id,
                'decided_at' => now(),
                'decision_note' => trim('Programado para el '.$runAt->format('d/m/Y H:i').'. '.($data['note'] ?? '')),
            ])->save();
        });

        $evaluator->forget($application->id, $changeRequest->environment->key);
        $changeRequest->refresh()->requester->notify(new ProposalDecided($changeRequest, $runAt));

        $this->toast("Propuesta #{$changeRequest->id} aprobada: se aplicará el {$runAt->format('d/m/Y H:i')}.");

        return back();
    }

    // ---------------------------------------------------------------- Rechazado

    /**
     * POST /board/proposals/{changeRequest}/resubmit
     * Volver a proponer una rechazada: una propuesta nueva con los mismos cambios (desde
     * cómo está ahora el flag). La rechazada se queda como estaba, en el historial.
     */
    public function resubmit(Request $request, ChangeRequest $changeRequest): RedirectResponse
    {
        $changeRequest->load('application', 'environment', 'items.state.feature', 'items.state.environment');
        Gate::authorize('resubmit', $changeRequest);
        $application = $changeRequest->application;

        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']], $this->reasonMessages());

        $changes = [];
        foreach ($changeRequest->items as $item) {
            $state = $item->state;
            $current = $state->snapshot($application);
            $target = EnvironmentFeature::normalizeValue($item->new_value, $application);
            if ($state->feature === null || $state->feature->isArchived()) {
                throw ValidationException::withMessages(['reason' => 'Uno de sus flags está archivado o eliminado.']);
            }
            if ($target === $current) {
                continue; // ese ya está así
            }
            if ($blocked = RolloutOrder::violation($state, $current, $target)) {
                throw ValidationException::withMessages(['reason' => $blocked]);
            }
            $changes[] = [$state, $target];
        }

        if ($changes === []) {
            throw ValidationException::withMessages(['reason' => 'Los flags ya están así: no hay nada que proponer.']);
        }

        $new = ChangeRequest::propose($request->user(), (string) $request->ip(), $application,
            $changeRequest->environment, $data['reason'], $changes);

        $this->toast("Propuesta #{$new->id} enviada de nuevo (era la #{$changeRequest->id}).");

        return back();
    }

    // ---------------------------------------------------------------- Programado

    /**
     * PATCH /board/scheduled/{scheduledChange}?group=1
     * Editar un cambio programado: cuándo, qué hace y el motivo. Con group=1, todos los
     * de la tarjeta (misma vez y misma hora). Un horario ("de 9 a 13") se edita entero:
     * el final no puede quedar antes del inicio.
     */
    public function updateScheduled(Request $request, ScheduledChange $scheduledChange, FlagEvaluator $evaluator): RedirectResponse
    {
        $changes = $this->scheduledGroup($request, $scheduledChange);

        $data = $request->validate([
            'run_at' => ['required', 'date', 'after:now'],
            'enabled' => ['required', 'boolean'],
            'percentage' => ['nullable', 'integer', 'min:1', 'max:100'],
            'reason' => ['required', 'string', 'min:5', 'max:450'],
        ], ['run_at.after' => 'La fecha y hora tienen que ser futuras.', ...$this->reasonMessages()]);

        $runAt = Carbon::parse($data['run_at']);
        foreach ($changes as $change) {
            $paired = $change->paired_id ? ScheduledChange::find($change->paired_id) : null;
            if ($paired?->status === ScheduledChange::STATUS_PENDING) {
                // El inicio de un horario no puede pasar del final, ni el final antes del inicio.
                $isStart = $paired->run_at->gt($change->run_at);
                if ($isStart ? $runAt->gte($paired->run_at) : $runAt->lte($paired->run_at)) {
                    throw ValidationException::withMessages(['run_at' => 'Es parte de un horario: el inicio tiene que ir antes del final ('
                        .$paired->run_at->format('d/m/Y H:i').').']);
                }
            }
        }

        DB::transaction(function () use ($changes, $data, $runAt) {
            foreach ($changes as $change) {
                $locked = ScheduledChange::lockForUpdate()->findOrFail($change->id);
                if ($locked->status !== ScheduledChange::STATUS_PENDING) {
                    throw ValidationException::withMessages(['run_at' => 'Ese cambio ya no está pendiente.']);
                }
                $locked->forceFill([
                    'run_at' => $runAt,
                    'enabled' => $data['enabled'],
                    'percentage' => $data['enabled'] ? ($data['percentage'] ?? null) : null,
                    'reason' => $data['reason'],
                ])->save();
            }
        });

        foreach ($changes->map->state->unique('id') as $state) {
            $evaluator->forget($state->feature->application_id, $state->environment->key);
        }

        $this->toast('Cambio programado actualizado: se aplicará el '.$runAt->format('d/m/Y H:i').'.');

        return back();
    }

    /**
     * POST /board/scheduled/{scheduledChange}/run?group=1
     * Aplicarlo ya, a nombre de quien lo pulsa y con su permiso (en producción,
     * Release Manager o Admin). Si uno no se puede, no se aplica ninguno.
     */
    public function runScheduled(Request $request, ScheduledChange $scheduledChange, FlagChanger $changer): RedirectResponse
    {
        $changes = $this->scheduledGroup($request, $scheduledChange)
            ->sortBy(fn (ScheduledChange $change) => $change->state->environment->sort_order)->values();
        $user = $request->user();

        try {
            DB::transaction(function () use ($changes, $changer, $user, $request) {
                foreach ($changes as $change) {
                    $locked = ScheduledChange::lockForUpdate()->findOrFail($change->id);
                    if ($locked->status !== ScheduledChange::STATUS_PENDING) {
                        throw new RuntimeException('Ese cambio ya no está pendiente.');
                    }
                    $log = $changer->apply($change->state, fn (array $current) => $change->targetValue($current),
                        $user, (string) $request->ip(), Str::limit("Aplicado antes de hora (programado por {$change->user->name}): {$change->reason}", 500));
                    $locked->forceFill([
                        'status' => $log ? ScheduledChange::STATUS_APPLIED : ScheduledChange::STATUS_SKIPPED,
                        'result' => $log ? "Aplicado antes de hora por {$user->name}." : 'Ya estaba así.',
                        'audit_log_id' => $log?->id,
                    ])->save();
                }
            });
        } catch (RolloutOrderException|RuntimeException $e) {
            throw ValidationException::withMessages(['run' => $e->getMessage().' No se aplicó nada.']);
        }

        $this->toast($changes->count() > 1 ? "Aplicados {$changes->count()} cambios programados." : 'Cambio programado aplicado.');

        return back();
    }

    // ---------------------------------------------------------------- Aplicado / Revertido

    /**
     * POST /board/history/{auditLog}/redo
     * Rehacer lo que se revirtió: el flag vuelve a como estaba antes de la reversión.
     * Es un cambio nuevo (va a Aplicado), no otra reversión.
     */
    public function redo(Request $request, AuditLog $auditLog, FlagChanger $changer): RedirectResponse
    {
        [$state, $target] = $this->historyTarget($auditLog);
        abort_if($auditLog->reverts_id === null, 404, 'Solo se rehace un cambio revertido.');
        $this->authorizeUpdate($request, $state, $target, "Rehacer (#{$auditLog->id})");

        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:450']], $this->reasonMessages());

        try {
            $log = $changer->apply($state, fn () => $target, $request->user(), (string) $request->ip(),
                "Rehacer (#{$auditLog->id}): {$data['reason']}");
        } catch (RolloutOrderException $e) {
            throw ValidationException::withMessages(['reason' => $e->getMessage()]);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['reason' => $e->getMessage().' Vuelve a intentarlo cuando termine.']);
        }

        if ($log === null) {
            throw ValidationException::withMessages(['reason' => 'El flag ya está así: no hay nada que rehacer.']);
        }

        $this->toast("\"{$auditLog->feature->name}\" en {$auditLog->environment->name} volvió a como estaba antes de la reversión #{$auditLog->id}.");

        return back();
    }

    /**
     * POST /board/history/{auditLog}/propose
     * Proponer (Developer en producción) que el flag vuelva a como estaba antes de ese
     * registro: deshacer un cambio aplicado o rehacer uno revertido.
     */
    public function proposeFromHistory(Request $request, AuditLog $auditLog): RedirectResponse
    {
        [$state, $target] = $this->historyTarget($auditLog);
        Gate::authorize('propose', $state);
        $application = $auditLog->feature->application;

        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']], $this->reasonMessages());

        $current = $state->snapshot($application);
        if ($current === $target) {
            throw ValidationException::withMessages(['reason' => 'El flag ya está así: no hay nada que proponer.']);
        }
        if ($blocked = RolloutOrder::violation($state, $current, $target)) {
            throw ValidationException::withMessages(['reason' => $blocked]);
        }

        $proposal = ChangeRequest::propose($request->user(), (string) $request->ip(), $application, $state->environment,
            $data['reason'], [[$state, $target]]);

        $this->toast("Propuesta #{$proposal->id} enviada: se aplicará cuando la apruebe un Release Manager o Admin.");

        return back();
    }

    /**
     * POST /board/history/{auditLog}/schedule
     * Programar que el flag vuelva a como estaba antes de ese registro.
     */
    public function scheduleFromHistory(Request $request, AuditLog $auditLog, FlagEvaluator $evaluator): RedirectResponse
    {
        [$state, $target] = $this->historyTarget($auditLog);
        $label = $auditLog->reverts_id ? "Rehacer (#{$auditLog->id})" : "Volver atrás (#{$auditLog->id})";
        $this->authorizeUpdate($request, $state, $target, $label);

        $data = $request->validate([
            'run_at' => ['required', 'date', 'after:now'],
            'reason' => ['required', 'string', 'min:5', 'max:400'],
        ], ['run_at.after' => 'La fecha y hora tienen que ser futuras.', 'run_at.required' => 'Elige cuándo se aplica.', ...$this->reasonMessages()]);

        $this->ensureSchedulable($state, $target, 'run_at');

        $state->scheduledChanges()->create([
            'user_id' => $request->user()->id,
            'enabled' => $target['enabled'],
            'percentage' => $target['enabled'] ? $target['percentage'] : null,
            'run_at' => $data['run_at'],
            'batch_id' => (string) Str::uuid(),
            'reason' => "{$label}: {$data['reason']}",
            'ip_address' => (string) $request->ip(),
        ]);
        $evaluator->forget($state->feature->application_id, $state->environment->key);

        $this->toast('Programado para el '.Carbon::parse($data['run_at'])->format('d/m/Y H:i').'.');

        return back();
    }

    // ---------------------------------------------------------------- Crear

    /**
     * GET /board/catalog?application=tienda
     * Para el formulario "+ Nuevo": los flags de la aplicación (sin los archivados),
     * cómo están en cada ambiente y en qué ambientes puede proponer o programar quien mira.
     */
    public function catalog(Request $request): JsonResponse
    {
        $user = $request->user();
        $application = Application::where('key', (string) $request->query('application'))
            ->where('status', Application::STATUS_APPROVED)->firstOrFail();
        $environments = Environment::orderBy('sort_order')->get();

        $features = $application->features()->whereNull('archived_at')->with('states.environment')->orderBy('name')->get();

        return response()->json([
            'roles' => (object) $application->roles(),
            'environments' => $environments->map(fn (Environment $environment) => [
                'key' => $environment->key,
                'name' => $environment->name,
                'propose' => $user->role->canProposeEnvironment($environment->key),
                'schedule' => $user->role->canEditEnvironment($environment->key),
            ])->values(),
            'features' => $features->map(fn ($feature) => [
                'key' => $feature->key,
                'name' => $feature->displayName(),
                // Módulo que lo contiene (null = suelto o de arriba), como en Feature Flags.
                'parent' => $feature->parent_key,
                'states' => (object) $feature->states->mapWithKeys(fn (EnvironmentFeature $state) => [
                    $state->environment->key => $state->snapshot($application),
                ])->all(),
            ])->values(),
        ]);
    }

    /**
     * Aplicaciones donde quien mira puede crear algo desde el tablero, o [] (Viewer).
     *
     * @return list<array{key: string, name: string}>
     */
    public static function creatableApplications(User $user): array
    {
        if ($user->role === Role::Viewer) {
            return [];
        }

        return array_values(Application::where('status', Application::STATUS_APPROVED)->orderBy('name')->get()
            ->map(fn (Application $app) => ['key' => $app->key, 'name' => $app->name])->all());
    }

    // ---------------------------------------------------------------- Ayudas

    /**
     * Los cambios programados de la tarjeta: ese y, con group=1, los de su misma vez y
     * hora. Todos pendientes y de ambientes que quien lo pide puede cambiar.
     *
     * @return Collection<int, ScheduledChange>
     */
    private function scheduledGroup(Request $request, ScheduledChange $scheduledChange): Collection
    {
        $scheduledChange->load('state.environment', 'state.feature.application', 'user');
        abort_unless($request->user()->can('update', $scheduledChange->state), 403, 'No tienes permiso para cambiar este ambiente.');
        abort_if($scheduledChange->status !== ScheduledChange::STATUS_PENDING, 409, 'Ese cambio ya no está pendiente.');

        if (! $request->boolean('group') || $scheduledChange->batch_id === null) {
            return collect([$scheduledChange]);
        }

        $group = ScheduledChange::pending()->with('state.environment', 'state.feature.application', 'user')
            ->where('batch_id', $scheduledChange->batch_id)
            ->where('run_at', $scheduledChange->run_at)
            ->get();

        abort_if($group->contains(fn (ScheduledChange $change) => $request->user()->cannot('update', $change->state)), 403,
            'Hay cambios de este grupo en ambientes que no puedes cambiar.');

        return $group;
    }

    /**
     * La fila del flag y el valor al que se vuelve con un registro del historial (su
     * "antes"): deshacer si es un cambio, rehacer si es una reversión.
     *
     * @return array{0: EnvironmentFeature, 1: array{enabled: bool, percentage: int, roles: list<string>, users: list<string>, users_off: list<string>}}
     */
    private function historyTarget(AuditLog $auditLog): array
    {
        $auditLog->load('feature.application', 'environment');
        $target = $auditLog->revertTarget();
        abort_if($target === null, 404, 'Este registro no se puede usar para un cambio nuevo.');

        $state = EnvironmentFeature::with('environment', 'feature.application')->where('feature_id', $auditLog->feature_id)
            ->where('environment_id', $auditLog->environment_id)->firstOrFail();

        return [$state, $target];
    }

    /**
     * Igual que al editar: sin permiso queda constancia del intento y luego el 403.
     *
     * @param  array<string, mixed>  $target
     */
    private function authorizeUpdate(Request $request, EnvironmentFeature $state, array $target, string $label): void
    {
        if ($request->user()->can('update', $state)) {
            return;
        }

        AuditLog::record($request, $state, AuditLog::RESULT_DENIED,
            oldValue: $state->snapshot($state->feature->application),
            newValue: $target,
            reason: $label.': '.Str::limit((string) $request->input('reason'), 400),
        );

        abort(403, 'No tienes permiso para cambiar este ambiente.');
    }

    /**
     * Un programado solo enciende, apaga o cambia el porcentaje: el valor de destino
     * tiene que tener los mismos roles y usuarios que ahora, y no estar archivado.
     *
     * @param  array{enabled: bool, percentage: int, roles: list<string>, users: list<string>, users_off: list<string>}  $target
     */
    private function ensureSchedulable(EnvironmentFeature $state, array $target, string $field): void
    {
        if ($problem = self::scheduleProblem($state, $target)) {
            throw ValidationException::withMessages([$field => $problem]);
        }
    }

    /**
     * Por qué no se puede programar ese valor, o null si se puede. Un programado solo
     * enciende, apaga o cambia el porcentaje (ver ScheduledChange::targetValue()). Lo usa
     * también BoardController para no ofrecer lo que luego se rechazaría.
     *
     * @param  array{enabled: bool, percentage: int, roles: list<string>, users: list<string>, users_off: list<string>}  $target
     */
    public static function scheduleProblem(EnvironmentFeature $state, array $target): ?string
    {
        $current = $state->snapshot($state->feature->application);

        if ($state->feature->isArchived()) {
            return "\"{$state->feature->name}\" está archivado: restáuralo para cambiarlo.";
        }
        if ($target['roles'] !== $current['roles'] || $target['users'] !== $current['users'] || $target['users_off'] !== $current['users_off']) {
            return "\"{$state->feature->name}\" cambia roles o usuarios: eso no se puede programar, "
                .'solo encender, apagar o el porcentaje. Apruébalo o cámbialo directamente.';
        }
        // Encendido al 0 % sin lista de usuarios no le llega a nadie (un programado lo pasaría al 100 %).
        if ($target['enabled'] && $target['percentage'] === 0 && $target['users'] === []) {
            return "\"{$state->feature->name}\" quedaría encendido al 0 %: no se puede programar así.";
        }

        return null;
    }

    /** @return array<string, string> */
    private function reasonMessages(): array
    {
        return [
            'reason.required' => 'Debes indicar el motivo del cambio.',
            'reason.min' => 'El motivo debe tener al menos 5 caracteres.',
        ];
    }

    private function toast(string $message): void
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);
    }
}
