<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\ChangeRequest;
use App\Models\ChangeRequestItem;
use App\Models\Environment;
use App\Models\EnvironmentFeature;
use App\Models\Feature;
use App\Notifications\ProposalDecided;
use App\Services\FlagChanger;
use App\Services\RolloutOrder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Página "Aprobaciones" (punto 6): en producción, un Developer propone y un Release
 * Manager o Admin aprueba (se aplica, a nombre de quien aprueba, con el motivo y
 * quién lo propuso en el historial) o rechaza. "Pasar de un ambiente a otro" también
 * crea propuestas cuando el destino necesita aprobación (ver PromotionController).
 */
class ChangeRequestController extends Controller
{
    /**
     * GET /approvals
     */
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', ChangeRequest::class);

        $user = $request->user();
        $with = [
            'application', 'environment:id,key,name', 'sourceEnvironment:id,name',
            'requester:id,name', 'decider:id,name',
            // Con los eliminados: las propuestas antiguas de un flag eliminado se siguen viendo.
            'items.state.featureWithTrashed:id,key,name,deleted_at',
            'items.state.environment:id,key',
        ];

        $map = fn (ChangeRequest $change) => [
            'id' => $change->id,
            'application' => $change->application->displayName(),
            'role_labels' => (object) $change->application->roles(),
            'environment' => $change->environment->name,
            'source' => $change->sourceEnvironment?->name, // "Pasar de un ambiente a otro"
            'requester' => $change->requester->name,
            'reason' => $change->reason,
            'status' => $change->status,
            'decider' => $change->decider?->name,
            'decided_at' => $change->decided_at?->diffForHumans(),
            'decision_note' => $change->decision_note,
            'created_at' => $change->created_at->diffForHumans(),
            'can_decide' => $user->can('decide', $change),
            'can_cancel' => $user->can('cancel', $change),
            'items' => $change->items->map(function (ChangeRequestItem $item) use ($change) {
                $current = $item->state->snapshot($change->application);

                return [
                    'feature' => $item->state->featureWithTrashed->displayName(),
                    'feature_key' => $item->state->featureWithTrashed->key,
                    'old_value' => $item->old_value,
                    'new_value' => $item->new_value,
                    'current_value' => $current,
                    // Alguien lo cambió después de proponerlo: se avisa al aprobar.
                    'changed_since' => $change->isPending()
                        && $current !== EnvironmentFeature::normalizeValue($item->old_value, $change->application),
                ];
            }),
        ];

        return Inertia::render('approvals/Index', [
            'pending' => ChangeRequest::pending()->with($with)->oldest()->get()->map($map),
            'recent' => ChangeRequest::where('status', '!=', ChangeRequest::STATUS_PENDING)
                ->with($with)->latest('decided_at')->limit(30)->get()->map($map),
        ]);
    }

    /**
     * POST /flags/{application}/{feature}/{environment}/propose
     * Propuesta de un flag (desde su celda en Feature Flags).
     */
    public function store(Request $request, Application $application, Feature $feature, Environment $environment): RedirectResponse
    {
        $state = EnvironmentFeature::where('feature_id', $feature->id)
            ->where('environment_id', $environment->id)
            ->firstOrFail();
        Gate::authorize('propose', $state);

        if ($feature->isArchived()) {
            throw ValidationException::withMessages(['enabled' => "\"{$feature->name}\" está archivado: restáuralo para cambiarlo."]);
        }

        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'percentage' => ['required', 'integer', 'min:0', 'max:100'],
            'roles' => ['nullable', 'array'],
            'roles.*' => ['string', Rule::in(array_keys($application->roles()))],
            'roles_mode' => ['nullable', Rule::in(['all', 'only', 'except'])], // ver Application::rolesFromForm()
            'users' => ['nullable', 'string', 'max:5000'], // usuarios concretos, ver EnvironmentFeature::userListsFromForm()
            'users_off' => ['nullable', 'string', 'max:5000'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'reason.required' => 'Debes indicar el motivo del cambio.',
            'reason.min' => 'El motivo debe tener al menos 5 caracteres.',
        ]);

        $newValue = [
            'enabled' => (bool) $data['enabled'],
            'percentage' => (int) $data['percentage'],
            'roles' => $application->rolesFromForm($data['roles'] ?? [], $data['roles_mode'] ?? 'only'),
            ...EnvironmentFeature::userListsFromForm($data),
        ];

        if ($newValue === $state->snapshot($application)) {
            throw ValidationException::withMessages(['enabled' => 'No hay cambios que proponer.']);
        }

        // Encendido por pasos: no se propone algo que luego no se podría aprobar.
        if ($blocked = RolloutOrder::violation($state, $state->snapshot($application), $newValue)) {
            throw ValidationException::withMessages(['enabled' => $blocked]);
        }

        ChangeRequest::propose($request->user(), (string) $request->ip(), $application, $environment,
            $data['reason'], [[$state, $newValue]]);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Propuesta enviada: \"{$feature->name}\" en {$environment->name} se aplicará cuando la apruebe un Release Manager o Admin.",
        ]);

        return back();
    }

    /**
     * POST /approvals/{changeRequest}/approve
     * Aplica todos sus flags juntos: si uno no se puede (alguien lo está editando), ninguno.
     */
    public function approve(Request $request, ChangeRequest $changeRequest, FlagChanger $changer): RedirectResponse
    {
        $changeRequest->load('environment', 'requester', 'items.state.feature.application', 'items.state.environment');
        Gate::authorize('decide', $changeRequest);

        $note = $request->validate(['note' => ['nullable', 'string', 'max:500']])['note'] ?? null;
        $reason = "Aprobado (#{$changeRequest->id}, propuesto por {$changeRequest->requester->name}): {$changeRequest->reason}";

        try {
            DB::transaction(function () use ($request, $changeRequest, $changer, $note, $reason) {
                // Bloqueada y releída: dos aprobaciones a la vez no la aplican dos veces.
                $locked = ChangeRequest::lockForUpdate()->findOrFail($changeRequest->id);
                if (! $locked->isPending()) {
                    throw new RuntimeException('Esta propuesta ya no está pendiente.');
                }

                foreach ($changeRequest->items as $item) {
                    $changer->apply($item->state, fn () => $item->new_value, $request->user(), (string) $request->ip(), $reason);
                }

                $locked->forceFill([
                    'status' => ChangeRequest::STATUS_APPROVED,
                    'decided_by' => $request->user()->id,
                    'decided_at' => now(),
                    'decision_note' => $note,
                ])->save();
            });
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['approve' => $e->getMessage().' No se aplicó nada.']);
        }

        $changeRequest->refresh()->requester->notify(new ProposalDecided($changeRequest));

        Inertia::flash('toast', ['type' => 'success', 'message' => "Propuesta #{$changeRequest->id} aprobada y aplicada en {$changeRequest->environment->name}."]);

        return back();
    }

    /**
     * POST /approvals/{changeRequest}/reject
     */
    public function reject(Request $request, ChangeRequest $changeRequest): RedirectResponse
    {
        $changeRequest->load('environment');
        Gate::authorize('decide', $changeRequest);

        $note = $request->validate([
            'note' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'note.required' => 'Explica por qué se rechaza.',
            'note.min' => 'El motivo debe tener al menos 5 caracteres.',
        ])['note'];

        $changeRequest->forceFill([
            'status' => ChangeRequest::STATUS_REJECTED,
            'decided_by' => $request->user()->id,
            'decided_at' => now(),
            'decision_note' => $note,
        ])->save();

        $changeRequest->requester->notify(new ProposalDecided($changeRequest));

        Inertia::flash('toast', ['type' => 'success', 'message' => "Propuesta #{$changeRequest->id} rechazada."]);

        return back();
    }

    /**
     * DELETE /approvals/{changeRequest}
     * Quien la propuso la retira.
     */
    public function cancel(Request $request, ChangeRequest $changeRequest): RedirectResponse
    {
        Gate::authorize('cancel', $changeRequest);

        $changeRequest->forceFill([
            'status' => ChangeRequest::STATUS_CANCELLED,
            'decided_by' => $request->user()->id,
            'decided_at' => now(),
        ])->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => "Propuesta #{$changeRequest->id} retirada."]);

        return back();
    }
}
