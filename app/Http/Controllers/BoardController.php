<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\ChangeRequest;
use App\Models\ChangeRequestItem;
use App\Models\Environment;
use App\Models\EnvironmentFeature;
use App\Models\Feature;
use App\Models\ScheduledChange;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tablero Kanban: el recorrido de cada cambio de un flag en una sola vista
 * (Propuesto → Programado → Aplicado, o Rechazado / Revertido).
 * No tiene tablas propias: junta lo que ya guardan Aprobaciones, los cambios
 * programados y el historial. Arrastrar una tarjeta es un atajo de las acciones de
 * esas páginas (aprobar, rechazar, cancelar, volver atrás): cada tarjeta dice cuáles
 * puede hacer quien mira ('actions') y la acción la hace el mismo endpoint de siempre,
 * con sus permisos y sus reglas.
 */
class BoardController extends Controller
{
    /** Tarjetas como máximo en Propuesto y Programado (lo pendiente suele ser poco). */
    public const LIMIT = 50;

    /** En las columnas de lo terminado, solo las más recientes: el resto, en el Historial. */
    public const DONE_LIMIT = 10;

    /**
     * GET /board?application=tienda&environment=production&user=2&days=30&q=checkout
     */
    public function __invoke(Request $request): Response
    {
        $viewer = $request->user();
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'], // buscador: flag, motivo, persona, aplicación o #número
            'application' => ['nullable', 'string'], // key; también las eliminadas
            'environment' => ['nullable', 'string'],
            'user' => ['nullable', 'integer'],
            'days' => ['nullable', 'in:7,30,90'], // para Aplicado, Rechazado y Revertido
        ]);

        $since = now()->subDays((int) ($filters['days'] ?? 7))->startOfDay();
        $application = $filters['application'] ?? null;
        $environment = $filters['environment'] ?? null;
        $user = $filters['user'] ?? null;

        // Buscador: sin distinguir mayúsculas ni el % y _ de LIKE. "#12" o "12" busca también el número.
        $search = trim((string) ($filters['q'] ?? ''));
        $like = $search === '' ? null : '%'.addcslashes($search, '%_\\').'%';
        $number = preg_match('/^#?(\d{1,9})$/', $search, $m) ? (int) $m[1] : null;
        // Aplicación o flag cuyo nombre o key contiene lo buscado (también los eliminados).
        $named = function (string $relation) use ($like): Closure {
            return fn (Builder $q) => $q->whereHas($relation, function (Builder $related) use ($like) {
                /** @var Builder<Application|Feature> $related */
                $related->withTrashed()->where(fn (Builder $w) => $w->where('name', 'ilike', $like)->orWhere('key', 'ilike', $like));
            });
        };
        $matchesApp = $named;
        $matchesFeature = $named;

        // ---- Propuesto y Rechazado: propuestas de Aprobaciones ----
        $proposals = fn (string $status) => ChangeRequest::where('status', $status)
            ->with(['application', 'environment:id,key,name', 'requester:id,name', 'decider:id,name',
                // Con los eliminados: las propuestas antiguas de un flag eliminado se siguen viendo.
                'items.state.featureWithTrashed:id,key,name,deleted_at', 'items.state.feature', 'items.state.environment:id,key,name'])
            ->when($application, fn (Builder $q, $key) => $q->whereHas(
                'application', fn (Builder $app) => $app->withTrashed()->where('key', $key),
            ))
            ->when($environment, fn (Builder $q, $key) => $q->whereRelation('environment', 'key', $key))
            // La persona puede ser quien propuso o quien decidió.
            ->when($user, fn (Builder $q, $id) => $q->where(
                fn (Builder $who) => $who->where('requested_by', $id)->orWhere('decided_by', $id),
            ))
            ->when($like, fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('reason', 'ilike', $like)
                ->orWhereRelation('requester', 'name', 'ilike', $like)
                ->orWhere($matchesApp('application'))
                ->orWhere($matchesFeature('items.state.featureWithTrashed'))
                ->when($number, fn (Builder $n, $id) => $n->orWhere('id', $id))));

        $proposalCard = fn (ChangeRequest $change) => [
            'id' => "cr-{$change->id}",
            'title' => "#{$change->id} · {$change->application->displayName()}",
            'environment' => $change->environment->name,
            'user' => $change->requester->name,
            'reason' => $change->reason,
            'role_labels' => (object) $change->application->roles(),
            'items' => $change->items->map(fn (ChangeRequestItem $item) => [
                'feature' => $item->state->featureWithTrashed->displayName(),
                'feature_key' => $item->state->featureWithTrashed->key,
                'old_value' => $item->old_value,
                'new_value' => $item->new_value,
            ])->values(),
            'note' => $change->decider
                ? "Rechazó {$change->decider->name}".($change->decision_note ? ": {$change->decision_note}" : '')
                : null,
            'time' => ($change->decided_at ?? $change->created_at)->diffForHumans(),
            'link' => 'approvals',
            'ref' => $change->id,
            // Lo que puede hacer quien mira al arrastrarla (mismas reglas que Aprobaciones).
            'actions' => array_keys(array_filter([
                'approve' => $viewer->can('decide', $change),
                'reject' => $viewer->can('decide', $change),
                // Aprobarla para una fecha: solo si los programados pueden hacer sus cambios.
                'schedule' => $viewer->can('decide', $change) && $change->items->every(
                    fn (ChangeRequestItem $item) => BoardMoveController::scheduleProblem(
                        $item->state, EnvironmentFeature::normalizeValue($item->new_value, $change->application)) === null),
                'cancel' => $viewer->can('cancel', $change),
                'edit' => $viewer->can('update', $change),
                'resubmit' => $viewer->can('resubmit', $change),
            ])),
            // Con un solo flag se edita también su valor; con varios, solo el motivo.
            'single' => $change->items->count() === 1,
        ];

        $proposed = $proposals(ChangeRequest::STATUS_PENDING)->oldest()->get();
        $rejected = $proposals(ChangeRequest::STATUS_REJECTED)
            ->where('decided_at', '>=', $since)->latest('decided_at')->get();

        // ---- Programado: cambios pendientes, juntos los de una misma vez y hora ----
        $scheduled = ScheduledChange::pending()
            ->with(['user:id,name', 'state.environment:id,key,name', 'state.feature:id,application_id,key,name', 'state.feature.application'])
            ->when($application, fn (Builder $q, $key) => $q->whereHas(
                'state.feature.application', fn (Builder $app) => $app->withTrashed()->where('key', $key),
            ))
            ->when($environment, fn (Builder $q, $key) => $q->whereRelation('state.environment', 'key', $key))
            ->when($user, fn (Builder $q, $id) => $q->where('user_id', $id))
            ->when($like, fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('reason', 'ilike', $like)
                ->orWhereRelation('user', 'name', 'ilike', $like)
                ->orWhere($matchesApp('state.feature.application'))
                ->orWhere($matchesFeature('state.feature'))))
            ->orderBy('run_at')
            ->orderBy('id')
            ->get()
            ->groupBy(fn (ScheduledChange $change) => ($change->batch_id ?? "s{$change->id}").'|'.$change->run_at->timestamp)
            ->map(function (Collection $group) use ($viewer) {
                /** @var ScheduledChange $first */
                $first = $group->first();
                $app = $first->state->feature->application;
                $environments = $group->map(fn (ScheduledChange $c) => $c->state->environment->name)->unique();

                return [
                    'id' => "sc-{$first->id}",
                    'title' => $app->displayName(),
                    'environment' => $environments->join(', '),
                    'user' => $first->user->name,
                    'reason' => $first->reason,
                    'role_labels' => (object) $app->roles(),
                    'items' => $group->map(function (ScheduledChange $change) use ($app) {
                        $current = $change->state->snapshot($app);

                        return [
                            'feature' => $change->state->feature->name,
                            'feature_key' => $change->state->feature->key,
                            'old_value' => $current,
                            'new_value' => $change->targetValue($current),
                        ];
                    })->unique('feature_key')->values(),
                    'note' => 'Se aplica el '.$first->run_at->format('d/m/Y H:i'),
                    'time' => $first->run_at->diffForHumans(),
                    'link' => 'flags',
                    'link_app' => $app->trashed() ? null : $app->key,
                    'ref' => $first->id,
                    // Los de una misma vez (batch) se cancelan juntos, como en Feature Flags.
                    'group' => $first->batch_id !== null,
                    // Cancelar, editar y aplicar ya: quien puede cambiar ese ambiente (en producción,
                    // Release Manager o Admin). Editar y aplicar piden poder cambiarlos todos.
                    'actions' => array_keys(array_filter([
                        'cancel' => $group->contains(fn (ScheduledChange $c) => $viewer->can('update', $c->state)),
                        'edit' => $group->every(fn (ScheduledChange $c) => $viewer->can('update', $c->state)),
                        'run' => $group->every(fn (ScheduledChange $c) => $viewer->can('update', $c->state)),
                    ])),
                    // Para el formulario de editar.
                    'schedule' => [
                        'run_at' => $first->run_at->toIso8601String(),
                        'enabled' => $first->enabled,
                        'percentage' => $first->percentage,
                    ],
                ];
            })
            ->values();

        // ---- Aplicado y Revertido: el historial (solo los cambios hechos) ----
        $logs = fn (bool $reverts) => AuditLog::where('result', AuditLog::RESULT_APPLIED)
            ->when($reverts, fn (Builder $q) => $q->whereNotNull('reverts_id'), fn (Builder $q) => $q->whereNull('reverts_id'))
            ->where('created_at', '>=', $since)
            ->with(['user:id,name', 'feature:id,application_id,key,name,deleted_at', 'feature.application', 'environment:id,key,name'])
            ->when($application, fn (Builder $q, $key) => $q->whereHas(
                'feature.application', fn (Builder $app) => $app->withTrashed()->where('key', $key),
            ))
            ->when($environment, fn (Builder $q, $key) => $q->whereRelation('environment', 'key', $key))
            ->when($user, fn (Builder $q, $id) => $q->where('user_id', $id))
            ->when($like, fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('reason', 'ilike', $like)
                ->orWhereRelation('user', 'name', 'ilike', $like)
                ->orWhere($matchesApp('feature.application'))
                ->orWhere($matchesFeature('feature'))
                ->when($number, fn (Builder $n, $id) => $n->orWhere('id', $id))))
            ->latest('created_at')
            ->latest('id');

        $logCard = function (AuditLog $log) use ($viewer) {
            // Volver a como estaba antes de este registro: deshacer un cambio aplicado o
            // rehacer uno revertido. La misma regla que el Historial: algo que cambiar y permiso.
            $target = $log->revertTarget();
            $state = $target === null ? null : EnvironmentFeature::with('feature.application', 'environment')
                ->where('feature_id', $log->feature_id)->where('environment_id', $log->environment_id)->first();
            $current = $state?->snapshot($log->feature->application);
            $changes = $state !== null && $current !== $target;
            $canUpdate = $changes && $viewer->can('update', $state);

            return [
                'id' => "al-{$log->id}",
                'title' => "#{$log->id} · {$log->feature->application->displayName()}",
                'environment' => $log->environment->name,
                'user' => $log->user->name,
                'reason' => $log->reason,
                'role_labels' => (object) $log->feature->application->roles(),
                'items' => [[
                    'feature' => $log->feature->displayName(),
                    'feature_key' => $log->feature->key,
                    'old_value' => $log->old_value,
                    'new_value' => $log->new_value,
                ]],
                'note' => $log->reverts_id ? "Deshace el cambio #{$log->reverts_id}" : null,
                'time' => $log->created_at->diffForHumans(),
                'link' => 'audit',
                'link_feature' => $log->feature_id,
                'ref' => $log->id,
                'actions' => array_keys(array_filter([
                    // Aplicado -> Revertido (deshacer) o Revertido -> Aplicado (rehacer).
                    'revert' => $canUpdate && $log->reverts_id === null,
                    'redo' => $canUpdate && $log->reverts_id !== null,
                    // Lo mismo, pero como propuesta (Developer en producción) o programado.
                    'propose_back' => $changes && $viewer->can('propose', $state),
                    'schedule_back' => $canUpdate && BoardMoveController::scheduleProblem($state, $target) === null,
                ])),
                // Para el diálogo: cómo está ahora y cómo quedará.
                'revert' => $canUpdate || ($changes && $viewer->can('propose', $state)) ? [
                    'current' => $current,
                    'target' => $target,
                    'changed_since' => $current !== EnvironmentFeature::normalizeValue((array) $log->new_value, $log->feature->application),
                ] : null,
            ];
        };

        // total: cuántas hay en realidad (el número de la columna), aunque se muestren menos.
        $column = fn (Collection $cards, int $limit, ?int $total = null) => [
            'cards' => $cards->take($limit)->values(),
            'total' => $total ?? $cards->count(),
        ];

        return Inertia::render('board/Index', [
            'columns' => [
                'proposed' => $column($proposed->map($proposalCard), self::LIMIT),
                'scheduled' => $column($scheduled, self::LIMIT),
                'applied' => $column($logs(false)->limit(self::DONE_LIMIT)->get()->map($logCard), self::DONE_LIMIT, $logs(false)->count()),
                'rejected' => $column($rejected->map($proposalCard), self::DONE_LIMIT),
                'reverted' => $column($logs(true)->limit(self::DONE_LIMIT)->get()->map($logCard), self::DONE_LIMIT, $logs(true)->count()),
            ],
            'since' => $since->toDateString(), // para el enlace "Ver todas en el Historial"
            'filters' => (object) $filters, // (object) para que llegue como {} y no [] si está vacío
            'options' => [
                'applications' => Application::forFilters()
                    ->map(fn (Application $app) => ['key' => $app->key, 'name' => $app->displayName()])
                    ->values(),
                'users' => User::orderBy('name')->get(['id', 'name']),
                'environments' => Environment::orderBy('sort_order')->get(['key', 'name']),
            ],
            // "+ Nuevo" en Propuesto (quien puede proponer) y en Programado (quien puede cambiar algún ambiente).
            'create' => [
                'applications' => BoardMoveController::creatableApplications($viewer),
                'propose' => Environment::pluck('key')->contains(fn (string $key) => $viewer->role->canProposeEnvironment($key)),
                'schedule' => Environment::pluck('key')->contains(fn (string $key) => $viewer->role->canEditEnvironment($key)),
            ],
        ]);
    }
}
