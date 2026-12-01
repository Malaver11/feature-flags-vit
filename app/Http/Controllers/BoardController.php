<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\ChangeRequest;
use App\Models\ChangeRequestItem;
use App\Models\Environment;
use App\Models\ScheduledChange;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tablero Kanban: el recorrido de cada cambio de un flag en una sola vista
 * (Propuesto → Programado → Aplicado, o Rechazado / Revertido).
 * Solo lectura: no tiene tablas propias, junta lo que ya guardan Aprobaciones,
 * los cambios programados y el historial. Las acciones siguen en sus páginas.
 */
class BoardController extends Controller
{
    /** Tarjetas como máximo en Propuesto y Programado (lo pendiente suele ser poco). */
    public const LIMIT = 50;

    /** En las columnas de lo terminado, solo las más recientes: el resto, en el Historial. */
    public const DONE_LIMIT = 10;

    /**
     * GET /board?application=tienda&environment=production&user=2&days=30
     */
    public function __invoke(Request $request): Response
    {
        $filters = $request->validate([
            'application' => ['nullable', 'string'], // key; también las eliminadas
            'environment' => ['nullable', 'string'],
            'user' => ['nullable', 'integer'],
            'days' => ['nullable', 'in:7,30,90'], // para Aplicado, Rechazado y Revertido
        ]);

        $since = now()->subDays((int) ($filters['days'] ?? 7))->startOfDay();
        $application = $filters['application'] ?? null;
        $environment = $filters['environment'] ?? null;
        $user = $filters['user'] ?? null;

        // ---- Propuesto y Rechazado: propuestas de Aprobaciones ----
        $proposals = fn (string $status) => ChangeRequest::where('status', $status)
            ->with(['application', 'environment:id,key,name', 'requester:id,name', 'decider:id,name',
                // Con los eliminados: las propuestas antiguas de un flag eliminado se siguen viendo.
                'items.state.featureWithTrashed:id,key,name,deleted_at'])
            ->when($application, fn (Builder $q, $key) => $q->whereHas(
                'application', fn (Builder $app) => $app->withTrashed()->where('key', $key),
            ))
            ->when($environment, fn (Builder $q, $key) => $q->whereRelation('environment', 'key', $key))
            // La persona puede ser quien propuso o quien decidió.
            ->when($user, fn (Builder $q, $id) => $q->where(
                fn (Builder $who) => $who->where('requested_by', $id)->orWhere('decided_by', $id),
            ));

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
            ->orderBy('run_at')
            ->orderBy('id')
            ->get()
            ->groupBy(fn (ScheduledChange $change) => ($change->batch_id ?? "s{$change->id}").'|'.$change->run_at->timestamp)
            ->map(function (Collection $group) {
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
            ->latest('created_at')
            ->latest('id');

        $logCard = fn (AuditLog $log) => [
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
        ];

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
                'applications' => Application::withTrashed()->orderBy('name')->get()
                    ->map(fn (Application $app) => ['key' => $app->key, 'name' => $app->displayName()])
                    ->values(),
                'users' => User::orderBy('name')->get(['id', 'name']),
                'environments' => Environment::orderBy('sort_order')->get(['key', 'name']),
            ],
        ]);
    }
}
