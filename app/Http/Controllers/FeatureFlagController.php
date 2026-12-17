<?php

namespace App\Http\Controllers;

use App\Exceptions\RolloutOrderException;
use App\Models\Application;
use App\Models\ApplicationToken;
use App\Models\ApplicationUser;
use App\Models\AuditLog;
use App\Models\ChangeRequestItem;
use App\Models\Environment;
use App\Models\EnvironmentFeature;
use App\Models\Feature;
use App\Models\ScheduledChange;
use App\Models\User;
use App\Services\FlagChanger;
use App\Services\FlagEvaluator;
use App\Services\RolloutOrder;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Controlador de la pantalla principal de feature flags.
 */
class FeatureFlagController extends Controller
{
    /** Mensajes del motivo obligatorio en los cambios masivos. */
    private const REASON_MESSAGES = [
        'reason.required' => 'Debes indicar el motivo del cambio.',
        'reason.min' => 'El motivo debe tener al menos 5 caracteres.',
    ];

    /**
     * GET /flags?app=tienda
     * Lista los flags de UNA aplicación (aprobada) con su estado en cada ambiente.
     * Sin ?app se muestra la primera.
     */
    public function index(Request $request): Response
    {
        // Pregunta a la Policy si el usuario puede ver la lista (viewAny).
        Gate::authorize('viewAny', EnvironmentFeature::class);

        $user = $request->user();
        $environments = Environment::orderBy('sort_order')->get(['id', 'key', 'name']);

        $applications = Application::where('status', Application::STATUS_APPROVED)->orderBy('name')->get();
        // Sin ?app= no se elige ninguna: la pantalla pide primero el proyecto.
        $application = $applications->firstWhere('key', $request->query('app'));

        // with(...) = "eager loading": trae todo en pocas consultas
        // en lugar de una consulta por cada flag (el famoso problema N+1).
        $features = Feature::with([
            'states.environment', 'states.lockedBy:id,name', 'descriptionEditor:id,name',
            'nameEditor:id,name', 'parentEditor:id,name',
            'states.scheduledChanges' => fn ($query) => $query
                ->where('status', ScheduledChange::STATUS_PENDING)
                ->orderBy('run_at')
                ->with('user:id,name'),
        ])
            ->where('application_id', $application?->id)
            ->active()
            ->orderBy('name')
            ->get();

        // Propuestas pendientes de aprobación por celda (punto 6).
        $proposals = ChangeRequestItem::whereHas('changeRequest', fn ($query) => $query->pending())
            ->selectRaw('environment_feature_id, count(*) as total')
            ->groupBy('environment_feature_id')
            ->pluck('total', 'environment_feature_id');

        // Cuántas celdas se programaron junto con cada cambio pendiente (para cancelarlas juntas).
        $groupSizes = ScheduledChange::pending()
            ->whereNotNull('batch_id')
            ->selectRaw('batch_id, count(distinct environment_feature_id) as cells')
            ->groupBy('batch_id')
            ->pluck('cells', 'batch_id');

        // Lo que informa el sistema de cada flag (nombre, módulo padre), por key.
        $declared = collect($application?->manifest['flags'] ?? [])->keyBy('key');

        $unused = Feature::unused()->whereIn('id', $features->pluck('id'))->pluck('id');

        // Nombres de los usuarios concretos de las listas: "Beto (Vendedor)" en vez de "2".
        $userLabels = $application ? $this->userLabels($application, $features) : [];

        // Damos al frontend una estructura cómoda:
        // states['production'] = ['enabled' => true, 'percentage' => 50, ...]
        $flags = $features->map(fn (Feature $feature) => [
            'id' => $feature->id,
            'key' => $feature->key,
            'name' => $feature->name,
            'description' => $feature->description,
            // Submódulos: key del módulo que lo contiene (null = no está dentro de otro).
            'parent' => $feature->parent_key,
            // Quién la escribió en el portal (null = la informó el sistema).
            'description_edited_by' => $feature->descriptionEditor?->name,
            // Editor del mapa: quién lo renombró o movió a mano (null = como lo detecta el
            // sistema), lo que informa el sistema (para "volver a lo detectado") y si es
            // un grupo creado en el portal.
            'name_edited_by' => $feature->name_edited_at ? ($feature->nameEditor->name ?? 'alguien') : null,
            'parent_edited_by' => $feature->parent_edited_at ? ($feature->parentEditor->name ?? 'alguien') : null,
            'system_name' => $declared[$feature->key]['name'] ?? null,
            'system_parent' => $declared[$feature->key]['parent'] ?? null,
            'group' => $feature->created_in_portal,
            'can_organize' => $user->can('organize', $feature),
            'can_edit_description' => $user->can('updateDescription', $feature),
            // Caducidad, archivar (Admin y Developer).
            'can_manage' => $user->can('manage', $feature),
            'expires_on' => $feature->expires_on?->toDateString(),
            'expired' => $feature->isExpired(),
            // Última vez que el código lo consultó (null = sin datos todavía).
            'last_used' => $feature->last_used_at?->diffForHumans(),
            'unused' => $unused->contains($feature->id),
            'states' => $feature->states->mapWithKeys(fn (EnvironmentFeature $state) => [
                $state->environment->key => [
                    'enabled' => $state->enabled,
                    'percentage' => $state->percentage,
                    'roles' => $state->roles ?? [],
                    'users' => $state->users ?? [], // usuarios concretos (ID o email)
                    'user_labels' => array_map(
                        fn (string $value) => $userLabels[$state->environment_id][$value] ?? $value,
                        $state->users ?? [],
                    ),
                    // Usuarios concretos a los que se les apaga (mandan sobre rol y porcentaje).
                    'users_off' => $state->users_off ?? [],
                    'users_off_labels' => array_map(
                        fn (string $value) => $userLabels[$state->environment_id][$value] ?? $value,
                        $state->users_off ?? [],
                    ),
                    // Fase 2: le decimos al frontend si puede editar esta celda,
                    // para deshabilitar los controles. Ojo: esto es solo para la UI;
                    // la seguridad REAL está en update(), que vuelve a verificar.
                    'can_edit' => $user->can('update', $state),
                    // Punto 6: sin permiso de editar, ¿puede proponer? (Developer en producción)
                    'can_propose' => $user->can('propose', $state),
                    'pending_proposals' => (int) ($proposals[$state->id] ?? 0),
                    // Fase 4: versión actual y reserva vigente (si hay).
                    'version' => $state->version,
                    'lock' => $this->lockInfo($state, $user),
                    // Cambios programados pendientes (la hora va en ISO: el navegador la muestra en la suya).
                    'scheduled' => $state->scheduledChanges->map(fn (ScheduledChange $change) => [
                        'id' => $change->id,
                        'enabled' => $change->enabled,
                        'percentage' => $change->percentage,
                        'run_at' => $change->run_at->toIso8601String(),
                        'notice_hours' => $change->notice_hours, // null = sin aviso a los usuarios
                        'paired' => $change->paired_id !== null, // parte de un horario
                        'group_size' => (int) ($groupSizes[$change->batch_id] ?? 1), // celdas programadas a la vez
                        'by' => $change->user->name,
                        'reason' => $change->reason,
                        'result' => $change->result, // p. ej. "Ana está editando este flag. Se reintentará."
                    ]),
                ],
            ]),
        ]);

        // Inertia::render busca resources/js/pages/flags/Index.vue
        // y le pasa estos datos como "props".
        return Inertia::render('flags/Index', [
            'environments' => $environments,
            'applications' => $applications->map->only('key', 'name')->values(),
            'application' => $application?->only('key', 'name'),
            'flags' => $flags,
            // Archivados: fuera de la tabla, en su propia sección.
            'archived' => $application ? $this->archivedFlags($application, $user) : [],
            'role' => [
                'value' => $user->role->value,
                'label' => $user->role->label(),
            ],
            // Roles de la aplicación a los que se puede limitar un flag.
            'clientRoles' => $application ? $this->clientRoleOptions($application) : [],
            'canOrganize' => $user->can('organize', Feature::class),
            // Qué ambientes lee de verdad algún sistema de la aplicación (ver readers()).
            'readers' => $application ? $this->readers($application) : [],
        ]);
    }

    /**
     * Por ambiente, cuándo consultó un sistema de la aplicación con el token de ese ambiente:
     * ['development' => ['last' => 'hace 2 minutos', 'recent' => true], 'production' => null, ...]
     *
     * Un cambio solo lo notan los sistemas que leen ese ambiente: así se ve en Feature Flags
     * (y avisa en Editar) cuando se toca un ambiente que nadie está leyendo.
     * "recent" = en las últimas 24 h, igual que la alerta del Dashboard.
     *
     * @return array<string, array{last: string, recent: bool}|null>
     */
    private function readers(Application $application): array
    {
        $lastUse = $application->tokens()
            ->whereNotNull('last_used_at')
            ->with('environment:id,key')
            ->get()
            ->mapWithKeys(fn (ApplicationToken $token) => [$token->environment->key => $token->last_used_at]);

        return Environment::orderBy('sort_order')->pluck('key')
            ->mapWithKeys(fn (string $key) => [
                $key => isset($lastUse[$key]) ? [
                    'last' => $lastUse[$key]->diffForHumans(),
                    'recent' => $lastUse[$key]->gt(now()->subDay()),
                ] : null,
            ])
            ->all();
    }

    /**
     * PATCH /flags/{application}/{feature}
     * Qué hace el flag o módulo, escrito por una persona. Desde ese momento el
     * sistema conectado ya no la cambia; vacía, vuelve a usarse la del sistema.
     */
    public function updateDescription(Request $request, Application $application, Feature $feature): RedirectResponse
    {
        Gate::authorize('updateDescription', $feature);

        $description = trim((string) $request->validate([
            'description' => ['nullable', 'string', 'max:1000'],
        ])['description']);

        if ($description === '') {
            $declared = collect($application->manifest['flags'] ?? [])->firstWhere('key', $feature->key);
            $feature->forceFill([
                'description' => $declared['description'] ?? null,
                'description_edited_by' => null,
                'description_edited_at' => null,
            ])->save();
        } else {
            $feature->forceFill([
                'description' => $description,
                'description_edited_by' => $request->user()->id,
                'description_edited_at' => now(),
            ])->save();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => "Descripción de \"{$feature->name}\" guardada."]);

        return back();
    }

    /**
     * PATCH /flags/{application}/{feature}/expiry
     * Fecha de caducidad (para los flags temporales: "quitar antes de diciembre").
     * No apaga nada: cuando llega, el Dashboard y Feature Flags avisan. Vacía = sin fecha.
     */
    public function updateExpiry(Request $request, Application $application, Feature $feature): RedirectResponse
    {
        Gate::authorize('manage', $feature);

        $date = $request->validate([
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
        ], [
            'expires_on.date_format' => 'La fecha no es válida.',
        ])['expires_on'] ?? null;

        $feature->forceFill(['expires_on' => $date])->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => $date
            ? "\"{$feature->name}\" caduca el ".$feature->expires_on->translatedFormat('j \d\e F \d\e Y').'.'
            : "\"{$feature->name}\" ya no tiene fecha de caducidad."]);

        return back();
    }

    /**
     * POST /flags/{application}/{feature}/archive
     * Lo saca de la lista y deja de poder cambiarse. Los sistemas siguen recibiendo el
     * valor que tiene ahora, así que no cambia nada para sus usuarios. No se archiva
     * con cambios programados o propuestas pendientes (se quedarían sin aplicar).
     */
    public function archive(Request $request, Application $application, Feature $feature): RedirectResponse
    {
        Gate::authorize('manage', $feature);
        abort_if($feature->isArchived(), 409, 'Ese flag ya está archivado.');

        $pending = [];
        $scheduled = ScheduledChange::pending()->whereRelation('state', 'feature_id', $feature->id)->count();
        if ($scheduled > 0) {
            $pending[] = "{$scheduled} cambio(s) programado(s)";
        }
        $proposals = ChangeRequestItem::whereRelation('state', 'feature_id', $feature->id)
            ->whereHas('changeRequest', fn ($query) => $query->pending())
            ->count();
        if ($proposals > 0) {
            $pending[] = "{$proposals} propuesta(s) pendiente(s) de aprobación";
        }
        if ($pending !== []) {
            throw ValidationException::withMessages([
                'archive' => "\"{$feature->name}\" tiene ".implode(' y ', $pending).'. Cancélalos o espera a que se decidan antes de archivarlo.',
            ]);
        }

        $feature->forceFill(['archived_at' => now(), 'archived_by' => $request->user()->id])->save();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "\"{$feature->name}\" archivado. Los sistemas siguen recibiendo su valor actual; puedes restaurarlo cuando quieras.",
        ]);

        return back();
    }

    /**
     * POST /flags/{application}/{feature}/restore
     * Vuelve a la lista con el mismo estado que tenía.
     */
    public function restore(Request $request, Application $application, Feature $feature): RedirectResponse
    {
        Gate::authorize('manage', $feature);

        $feature->forceFill(['archived_at' => null, 'archived_by' => null])->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => "\"{$feature->name}\" restaurado."]);

        return back();
    }

    /**
     * DELETE /flags/{application}/{feature}
     * Solo Admin y solo archivados. Los sistemas dejan de recibirlo (usan su valor por
     * defecto) y no vuelve aunque el código lo siga declarando. El historial se conserva
     * ("(eliminado)"), por eso es un borrado suave. Hay que escribir su key para confirmar.
     */
    public function destroy(Request $request, Application $application, Feature $feature, FlagEvaluator $evaluator): RedirectResponse
    {
        Gate::authorize('delete', $feature);

        $request->validate([
            'confirmation' => ['required', 'string', Rule::in([$feature->key])],
        ], [
            'confirmation.required' => "Escribe {$feature->key} para confirmar.",
            'confirmation.in' => "Escribe {$feature->key} para confirmar.",
        ]);

        $feature->forceFill(['deleted_by' => $request->user()->id])->save();
        $feature->delete();

        $evaluator->forgetApplication($application);

        Inertia::flash('toast', ['type' => 'success', 'message' => "\"{$feature->name}\" eliminado. Su historial se conserva."]);

        return back();
    }

    /**
     * POST /flags/{feature}/{environment}/lock
     * Fase 4: "reservar el asiento" al abrir el diálogo de edición.
     *
     * Responde JSON (no una página), porque lo llama el frontend con fetch():
     *  200 -> reserva conseguida + datos frescos del flag para el formulario
     *  409 -> otro usuario la tiene; decimos quién y cuántos segundos faltan
     */
    public function lock(Request $request, Application $application, Feature $feature, Environment $environment): JsonResponse
    {
        $state = $this->findState($feature, $environment);
        Gate::authorize('update', $state); // sin permiso de edición no hay reserva
        abort_if($feature->isArchived(), 409, "\"{$feature->name}\" está archivado: restáuralo para cambiarlo.");

        if (! $state->acquireLock($request->user())) {
            $state->load('lockedBy:id,name');

            return response()->json([
                'message' => "{$state->lockedBy->name} está editando este flag.",
                'lock' => $this->lockInfo($state, $request->user()),
            ], 409); // 409 Conflict
        }

        return response()->json([
            'lock' => $this->lockInfo($state, $request->user()),
            // Datos recién leídos: el formulario parte de la versión más actual.
            'state' => [
                'enabled' => $state->enabled,
                'percentage' => $state->percentage,
                'roles' => $state->roles ?? [],
                'users' => $state->users ?? [],
                'users_off' => $state->users_off ?? [],
                'version' => $state->version,
            ],
        ]);
    }

    /**
     * GET /flags/{application}/{feature}/{environment}/users?q=beto&selected[]=2
     * Buscador de "usuarios concretos": los usuarios del sistema que ya consultaron sus
     * flags en ese ambiente, por nombre, email o ID (los 20 más recientes si no se busca
     * nada). "selected" devuelve los datos de los que ya están en la lista; los que el
     * portal no conoce vuelven solo con su valor. Solo para quien puede editar o proponer.
     */
    public function users(Request $request, Application $application, Feature $feature, Environment $environment): JsonResponse
    {
        $state = $this->findState($feature, $environment);
        abort_unless($request->user()->can('update', $state) || $request->user()->can('propose', $state), 403);

        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'selected' => ['nullable', 'array', 'max:'.EnvironmentFeature::MAX_USERS],
            'selected.*' => ['string', 'max:255'],
        ]);

        $known = ApplicationUser::where('application_id', $application->id)->where('environment_id', $environment->id);
        $q = trim((string) ($data['q'] ?? ''));

        $results = (clone $known)
            ->when($q !== '', function ($query) use ($q) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';
                $query->where(fn ($query) => $query
                    ->where('external_id', $q)
                    ->orWhere('name', 'ilike', $like)
                    ->orWhere('email', 'ilike', $like));
            })
            ->orderByDesc('last_seen_at')
            ->limit(20)
            ->get();

        $selected = EnvironmentFeature::normalizeUsers($data['selected'] ?? []);
        $found = $selected === [] ? collect() : (clone $known)
            ->where(fn ($query) => $query->whereIn('external_id', $selected)->orWhereIn('email', $selected))
            ->get();

        $roles = $application->roles();

        return response()->json([
            'results' => $results->map(fn (ApplicationUser $user) => $this->userOption($user, $roles))->values(),
            'selected' => collect($selected)->map(function (string $value) use ($found, $roles) {
                $user = $found->first(fn (ApplicationUser $user) => $user->external_id === $value || $user->email === $value);

                return $user ? [...$this->userOption($user, $roles), 'value' => $value] : ['value' => $value, 'id' => null];
            })->values(),
        ]);
    }

    /**
     * Un usuario para el buscador. "value" es lo que se guarda en la lista (su ID).
     *
     * @param  array<string, string>  $roles
     * @return array{value: string, id: string, name: string|null, email: string|null, role: string|null, last_seen: string}
     */
    private function userOption(ApplicationUser $user, array $roles): array
    {
        return [
            'value' => $user->external_id,
            'id' => $user->external_id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role === null ? null : ($roles[$user->role] ?? $user->role),
            'last_seen' => $user->last_seen_at->diffForHumans(),
        ];
    }

    /**
     * DELETE /flags/{feature}/{environment}/lock
     * Fase 4: liberar la reserva al cancelar/cerrar el diálogo.
     */
    public function unlock(Request $request, Application $application, Feature $feature, Environment $environment): HttpResponse
    {
        $this->findState($feature, $environment)->releaseLock($request->user());

        return response()->noContent(); // 204: hecho, sin contenido
    }

    /**
     * PATCH /flags/{feature}/{environment}
     * Cambia el estado de un flag en un ambiente y lo registra en auditoría.
     *
     * Gracias a "route model binding" ({feature:key} en la ruta), Laravel busca
     * automáticamente el Feature y el Environment por su columna "key".
     * Si no existen, responde 404 solo.
     */
    public function update(Request $request, Application $application, Feature $feature, Environment $environment, FlagEvaluator $evaluator): RedirectResponse
    {
        $user = $request->user();
        $state = $this->findState($feature, $environment);

        // Fase 2 + 3: si la Policy dice que no, PRIMERO dejamos constancia del
        // intento en auditoría y DESPUÉS respondemos 403.
        if ($user->cannot('update', $state)) {
            AuditLog::record(
                $request,
                $state,
                AuditLog::RESULT_DENIED,
                oldValue: $state->snapshot($application),
                // Lo que intentó poner. Los datos no están validados, así que
                // los convertimos a tipos seguros antes de guardarlos.
                newValue: [
                    'enabled' => $request->boolean('enabled'),
                    'percentage' => (int) $request->input('percentage'),
                    'roles' => rescue(fn () => $application->rolesFromForm(
                        (array) $request->input('roles', []),
                        (string) $request->input('roles_mode', 'only'),
                    ), [], report: false),
                    'users' => rescue(fn () => EnvironmentFeature::usersFromForm(
                        Str::limit((string) $request->input('users'), 5000, ''),
                    ), [], report: false),
                    'users_off' => rescue(fn () => EnvironmentFeature::usersFromForm(
                        Str::limit((string) $request->input('users_off'), 5000, ''),
                    ), [], report: false),
                ],
                reason: Str::limit((string) $request->input('reason'), 500) ?: null,
            );

            abort(403, 'No tienes permiso para cambiar este ambiente.');
        }

        $this->ensureActive($feature);

        // Si la validación falla, Laravel regresa a la página con los errores
        // y Inertia los pone disponibles en el formulario.
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'percentage' => ['required', 'integer', 'min:0', 'max:100'],
            // Roles de la aplicación a los que se limita el flag; vacío = todos.
            'roles' => ['nullable', 'array'],
            'roles.*' => ['string', Rule::in(array_keys($application->roles()))],
            // "only" = los marcados lo reciben; "except" = se apaga para los marcados.
            'roles_mode' => ['nullable', Rule::in(['all', 'only', 'except'])],
            // Usuarios concretos (ID o email) separados por comas o líneas; vacío = nadie.
            'users' => ['nullable', 'string', 'max:5000'],
            // Usuarios concretos a los que se les apaga, igual que "users".
            'users_off' => ['nullable', 'string', 'max:5000'],
            // Fase 3: el motivo es obligatorio.
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            // Fase 4: la versión que el usuario tenía al abrir el formulario.
            'version' => ['required', 'integer'],
        ], [
            'reason.required' => 'Debes indicar el motivo del cambio.',
            'reason.min' => 'El motivo debe tener al menos 5 caracteres.',
        ]);

        $oldValue = $state->snapshot($application);
        $newValue = [
            'enabled' => (bool) $data['enabled'],
            'percentage' => (int) $data['percentage'],
            'roles' => $application->rolesFromForm($data['roles'] ?? [], $data['roles_mode'] ?? 'only'),
            ...EnvironmentFeature::userListsFromForm($data),
        ];

        // Si no cambió nada, no ensuciamos el historial.
        if ($oldValue === $newValue) {
            throw ValidationException::withMessages([
                'enabled' => 'No hay cambios que guardar.',
            ]);
        }

        // Encendido por pasos: Producción solo si ya está encendido en Desarrollo y Pruebas.
        if ($blocked = RolloutOrder::violation($state, $oldValue, $newValue)) {
            throw ValidationException::withMessages(['enabled' => $blocked]);
        }

        // Transacción: el cambio del flag y su registro de auditoría se guardan
        // JUNTOS. Si uno falla, se deshacen ambos (nunca hay cambio sin auditoría).
        DB::transaction(function () use ($request, $user, $state, $oldValue, $newValue, $data) {
            // Fase 4: UN SOLO UPDATE atómico que solo se aplica si:
            //  - la versión sigue siendo la que el usuario vio (nadie guardó antes), y
            //  - la reserva sigue siendo suya y no ha vencido.
            // A la vez sube la versión (+1) y libera la reserva.
            $affected = EnvironmentFeature::query()
                ->whereKey($state->id)
                ->where('version', $data['version'])
                ->where('locked_by', $user->id)
                ->where('locked_until', '>=', now())
                ->update([
                    ...$newValue,
                    // UPDATE directo: aquí no actúa el cast "array" del modelo.
                    'roles' => json_encode($newValue['roles']),
                    'users' => json_encode($newValue['users']),
                    'users_off' => json_encode($newValue['users_off']),
                    'version' => DB::raw('version + 1'),
                    'locked_by' => null,
                    'locked_until' => null,
                ]);

            // 0 filas afectadas = alguna condición falló. Explicamos cuál.
            if ($affected === 0) {
                throw $this->conflictError($state->fresh(), $user, (int) $data['version']);
            }

            AuditLog::record(
                $request,
                $state,
                AuditLog::RESULT_APPLIED,
                oldValue: $oldValue,
                newValue: $newValue,
                reason: $data['reason'],
            );
        });

        // Fase 5: el flag cambió -> borramos la caché de ese ambiente para que
        // la API responda con el valor nuevo desde la próxima petición.
        // (Lo hacemos a mano porque el UPDATE de arriba es una consulta directa
        // y no dispara eventos de Eloquent.)
        $evaluator->forget($application->id, $environment->key);

        // Mensaje "toast" que aparece en la esquina (mecanismo del starter kit).
        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Flag \"{$feature->name}\" actualizado en {$environment->name}.",
        ]);

        // Con Inertia, redirigir "back" recarga los props de la página
        // sin recargar el navegador completo.
        return back();
    }

    /**
     * POST /flags/{application}/bulk/{environment}
     * Apaga o enciende de una vez varios flags de una aplicación en un ambiente
     * (por ejemplo, todo producción por mantenimiento). Ver switchStates().
     */
    public function bulkUpdate(Request $request, Application $application, Environment $environment, FlagEvaluator $evaluator): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'features' => ['required', 'array', 'min:1'],
            'features.*' => ['string'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'features.required' => 'Marca al menos un flag.',
            ...self::REASON_MESSAGES,
        ]);

        $states = EnvironmentFeature::with(['feature', 'environment'])
            ->where('environment_id', $environment->id)
            ->whereHas('feature', fn ($query) => $query
                ->where('application_id', $application->id)
                ->whereIn('key', $data['features'])
                ->whereNull('archived_at')) // los archivados no se cambian
            ->get();

        [$changed, $skipped] = $this->switchStates($request, $application, $states, (bool) $data['enabled'], $data['reason'],
            label: fn (EnvironmentFeature $state) => $state->feature->name);

        $evaluator->forget($application->id, $environment->key);

        $this->flashSwitchResult($changed, $skipped, (bool) $data['enabled'],
            done: count($changed)." flag(s) %s en {$environment->name}.",
            nothing: "No había nada que cambiar en {$environment->name}.");

        return back();
    }

    /**
     * POST /flags/{application}/{feature}/environments
     * Apaga o enciende UN flag o módulo en varios ambientes a la vez
     * (desarrollo, staging y producción, o los que se marquen). Ver switchStates().
     */
    public function updateEverywhere(Request $request, Application $application, Feature $feature, FlagEvaluator $evaluator): RedirectResponse
    {
        $this->ensureActive($feature);

        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'environments' => ['required', 'array', 'min:1'],
            'environments.*' => ['string'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'environments.required' => 'Marca al menos un ambiente.',
            ...self::REASON_MESSAGES,
        ]);

        $states = EnvironmentFeature::with(['feature', 'environment'])
            ->where('feature_id', $feature->id)
            ->whereHas('environment', fn ($query) => $query->whereIn('key', $data['environments']))
            ->get()
            // En orden (Desarrollo -> Pruebas -> Producción): así encender todos a la vez
            // cumple el encendido por pasos.
            ->sortBy('environment.sort_order')
            ->values();

        [$changed, $skipped] = $this->switchStates($request, $application, $states, (bool) $data['enabled'], $data['reason'],
            label: fn (EnvironmentFeature $state) => $state->environment->name);

        foreach ($states as $state) {
            $evaluator->forget($application->id, $state->environment->key);
        }

        $this->flashSwitchResult($changed, $skipped, (bool) $data['enabled'],
            done: "\"{$feature->name}\" %s en: ".implode(', ', $changed).'.',
            nothing: "\"{$feature->name}\" ya estaba así en los ambientes elegidos.");

        return back();
    }

    /**
     * POST /flags/{application}/edit-many
     * "Editar" de una fila (un flag en varios ambientes) o de una columna (varios flags
     * en un ambiente): pone a todas las celdas elegidas el mismo encendido, porcentaje y
     * roles, como si se editaran una a una. La lista de usuarios concretos de cada celda
     * no se toca (cada ambiente tiene la suya).
     *
     * Mismas reglas que Editar: permiso del rol sobre cada ambiente (si falta en alguno,
     * no se cambia nada y queda registrado), motivo obligatorio, encendido por pasos y una
     * entrada de historial por celda (FlagChanger). Las que alguien está editando, o que no
     * se pueden encender todavía, se saltan y se dice cuáles.
     */
    public function updateMany(Request $request, Application $application, FlagChanger $changer): RedirectResponse
    {
        $data = $request->validate([
            'features' => ['required', 'array', 'min:1'],
            'features.*' => ['string'],
            'environments' => ['required', 'array', 'min:1'],
            'environments.*' => ['string'],
            'enabled' => ['required', 'boolean'],
            'percentage' => ['required', 'integer', 'min:0', 'max:100'],
            'roles' => ['nullable', 'array'],
            'roles.*' => ['string', Rule::in(array_keys($application->roles()))],
            'roles_mode' => ['nullable', Rule::in(['all', 'only', 'except'])],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'features.required' => 'Marca al menos un flag.',
            'environments.required' => 'Marca al menos un ambiente.',
            ...self::REASON_MESSAGES,
        ]);

        $value = [
            'enabled' => (bool) $data['enabled'],
            'percentage' => (int) $data['percentage'],
            'roles' => $application->rolesFromForm($data['roles'] ?? [], $data['roles_mode'] ?? 'only'),
        ];
        $reason = 'Edición en grupo: '.$data['reason'];

        $states = EnvironmentFeature::with(['feature', 'environment'])
            ->whereHas('environment', fn ($query) => $query->whereIn('key', $data['environments']))
            ->whereHas('feature', fn ($query) => $query
                ->where('application_id', $application->id)
                ->whereIn('key', $data['features'])
                ->whereNull('archived_at')) // los archivados no se cambian
            ->get()
            // En orden de ambiente (Desarrollo -> Pruebas -> Producción): así encender en
            // todos a la vez cumple el encendido por pasos.
            ->sortBy(fn (EnvironmentFeature $state) => [$state->environment->sort_order, $state->feature->name])
            ->values();

        $user = $request->user();
        $denied = $states->reject(fn (EnvironmentFeature $state) => $user->can('update', $state));
        if ($denied->isNotEmpty()) {
            foreach ($denied as $state) {
                $oldValue = $state->snapshot($application);
                AuditLog::record($request, $state, AuditLog::RESULT_DENIED,
                    oldValue: $oldValue,
                    newValue: [...$oldValue, ...$value],
                    reason: $reason,
                );
            }

            abort(403, 'No tienes permiso para cambiar '.$denied->map(fn ($state) => $state->environment->name)->unique()->implode(', ').'.');
        }

        $label = fn (EnvironmentFeature $state) => count($data['features']) === 1
            ? $state->environment->name
            : $state->feature->name;

        $changed = [];
        $skipped = [];
        foreach ($states as $state) {
            try {
                $log = $changer->apply($state, fn (array $current) => [...$current, ...$value], $user, (string) $request->ip(), $reason);
                if ($log !== null) {
                    $changed[] = $label($state);
                }
            } catch (RolloutOrderException $e) {
                $skipped[] = $label($state).' (falta encenderlo en '.implode(', ', RolloutOrder::missing($state)).')';
            } catch (RuntimeException $e) { // lo está editando otra persona
                $skipped[] = $label($state).' ('.$e->getMessage().')';
            }
        }

        $message = $changed
            ? 'Guardado en: '.implode(', ', $changed).'.'
            : 'No había nada que cambiar: ya estaban así.';
        if ($skipped) {
            $message .= ' Sin cambiar: '.implode(', ', $skipped).'.';
        }
        Inertia::flash('toast', ['type' => $skipped ? 'warning' : 'success', 'message' => $message]);

        return back();
    }

    /**
     * Apaga o enciende varias filas flag+ambiente de una vez, con las mismas reglas
     * que update(): permiso del rol sobre cada ambiente, motivo obligatorio y una
     * entrada de historial por fila ("Cambio masivo: ..."). Si alguna fila es de un
     * ambiente que el rol no puede cambiar, no se cambia nada (y queda registrado).
     * Las que otra persona está editando, o que no se pueden encender todavía por el
     * orden de los ambientes (RolloutOrder), se saltan. Al encender, un flag al 0 % pasa
     * al 100 % (si no, seguiría sin llegarle a nadie), salvo que tenga usuarios en la
     * lista (entonces es solo para ellos); porcentaje, roles y lista se respetan.
     *
     * @param  Collection<int, EnvironmentFeature>  $states  con feature y environment cargados
     * @param  Closure(EnvironmentFeature): string  $label  nombre de cada fila en el mensaje
     * @return array{0: list<string>, 1: list<string>} [cambiadas, saltadas]
     */
    private function switchStates(Request $request, Application $application, Collection $states, bool $enabled, string $reason, Closure $label): array
    {
        $user = $request->user();
        $reason = 'Cambio masivo: '.$reason;

        $denied = $states->reject(fn (EnvironmentFeature $state) => $user->can('update', $state));
        if ($denied->isNotEmpty()) {
            foreach ($denied as $state) {
                $oldValue = $state->snapshot($application);
                AuditLog::record($request, $state, AuditLog::RESULT_DENIED,
                    oldValue: $oldValue,
                    newValue: [...$oldValue, 'enabled' => $enabled],
                    reason: $reason,
                );
            }

            abort(403, 'No tienes permiso para cambiar '.$denied->map(fn ($state) => $state->environment->name)->unique()->implode(', ').'.');
        }

        $changed = [];
        $skipped = [];

        DB::transaction(function () use ($request, $user, $states, $application, $enabled, $reason, $label, &$changed, &$skipped) {
            foreach ($states as $state) {
                // Fila bloqueada mientras dura la transacción: nadie la cambia a la vez.
                $current = EnvironmentFeature::with('lockedBy:id,name')->lockForUpdate()->find($state->id);

                if ($current->isLocked() && ! $current->isLockedBy($user)) {
                    $skipped[] = $label($state)." (lo está editando {$current->lockedBy?->name})";

                    continue;
                }

                $oldValue = $current->snapshot($application);
                $newValue = [
                    ...$oldValue,
                    'enabled' => $enabled,
                    'percentage' => $enabled && $oldValue['percentage'] === 0 && $oldValue['users'] === []
                        ? 100 : $oldValue['percentage'],
                ];

                if ($oldValue === $newValue) {
                    continue;
                }

                // Encendido por pasos: los que falten en un ambiente anterior se saltan.
                if (RolloutOrder::violation($current, $oldValue, $newValue) !== null) {
                    $skipped[] = $label($state).' (falta encenderlo en '.implode(', ', RolloutOrder::missing($current)).')';

                    continue;
                }

                EnvironmentFeature::query()->whereKey($current->id)->update([
                    'enabled' => $newValue['enabled'],
                    'percentage' => $newValue['percentage'],
                    'version' => DB::raw('version + 1'),
                    'locked_by' => null,
                    'locked_until' => null,
                ]);

                AuditLog::record($request, $current, AuditLog::RESULT_APPLIED,
                    oldValue: $oldValue,
                    newValue: $newValue,
                    reason: $reason,
                );

                $changed[] = $label($state);
            }
        });

        return [$changed, $skipped];
    }

    /**
     * @param  list<string>  $changed
     * @param  list<string>  $skipped
     * @param  string  $done  con %s para "apagado(s)" / "encendido(s)"
     */
    private function flashSwitchResult(array $changed, array $skipped, bool $enabled, string $done, string $nothing): void
    {
        $message = $changed ? sprintf($done, $enabled ? 'encendido(s)' : 'apagado(s)') : $nothing;
        if ($skipped) {
            $message .= ' Sin cambiar: '.implode(', ', $skipped).'.';
        }

        Inertia::flash('toast', ['type' => $skipped ? 'warning' : 'success', 'message' => $message]);
    }

    /**
     * Un flag archivado no se cambia: primero hay que restaurarlo.
     *
     * @throws ValidationException
     */
    private function ensureActive(Feature $feature): void
    {
        if ($feature->isArchived()) {
            throw ValidationException::withMessages([
                'enabled' => "\"{$feature->name}\" está archivado: restáuralo para cambiarlo.",
            ]);
        }
    }

    /**
     * Busca la fila flag+ambiente (el seeder crea todas). 404 si no existe.
     */
    private function findState(Feature $feature, Environment $environment): EnvironmentFeature
    {
        return EnvironmentFeature::where('feature_id', $feature->id)
            ->where('environment_id', $environment->id)
            ->firstOrFail();
    }

    /**
     * [environment_id => ['2' => 'Beto (Vendedor)', 'ana@example.com' => 'Ana (Admin)']] con los
     * usuarios de las listas que el portal conoce (los que ya consultaron sus flags).
     *
     * @param  Collection<int, Feature>  $features  con states cargados
     * @return array<int, array<string, string>>
     */
    private function userLabels(Application $application, Collection $features): array
    {
        $values = $features->flatMap(fn (Feature $feature) => $feature->states->flatMap(
            fn (EnvironmentFeature $state) => [...($state->users ?? []), ...($state->users_off ?? [])],
        ))
            ->unique()->values()->all();

        if ($values === []) {
            return [];
        }

        $roles = $application->roles();
        $labels = [];
        ApplicationUser::where('application_id', $application->id)
            ->where(fn ($query) => $query->whereIn('external_id', $values)->orWhereIn('email', $values))
            ->get()
            ->each(function (ApplicationUser $user) use (&$labels, $roles) {
                $label = ($user->name ?? $user->email ?? $user->external_id)
                    .($user->role !== null ? ' ('.($roles[$user->role] ?? $user->role).')' : '');
                $labels[$user->environment_id][$user->external_id] = $label;
                if ($user->email !== null) {
                    $labels[$user->environment_id][$user->email] = $label;
                }
            });

        return $labels;
    }

    /**
     * Los flags archivados de la aplicación, con lo necesario para restaurarlos o
     * eliminarlos (qué valor tomarán los sistemas y si el código aún los consulta).
     *
     * @return array<int, array<string, mixed>>
     */
    private function archivedFlags(Application $application, User $user): array
    {
        $features = Feature::with(['states.environment', 'archivedBy:id,name', 'application'])
            ->where('application_id', $application->id)
            ->whereNotNull('archived_at')
            ->latest('archived_at')
            ->get();

        $unused = Feature::unused()->whereIn('id', $features->pluck('id'))->pluck('id');

        return $features->map(fn (Feature $feature) => [
            'id' => $feature->id,
            'key' => $feature->key,
            'name' => $feature->name,
            'description' => $feature->description,
            'archived' => $feature->archived_at->diffForHumans(),
            'archived_by' => $feature->archivedBy?->name,
            'last_used' => $feature->last_used_at?->diffForHumans(),
            // El código lo consultó hace poco: al eliminarlo, el sistema pasa a su valor por defecto.
            'in_use' => $feature->last_used_at !== null && ! $unused->contains($feature->id),
            // Lo que usará el sistema si se elimina (null = no lo declaró: apagado).
            'default' => $feature->declaredDefault(),
            'states' => $feature->states->mapWithKeys(fn (EnvironmentFeature $state) => [
                $state->environment->key => [
                    'enabled' => $state->enabled,
                    'percentage' => $state->percentage,
                    'roles' => $state->roles ?? [],
                    'users' => $state->users ?? [],
                    'users_off' => $state->users_off ?? [],
                ],
            ]),
            'can_restore' => $user->can('manage', $feature),
            'can_delete' => $user->can('delete', $feature),
        ])->values()->all();
    }

    /**
     * [['value' => 'admin', 'label' => 'Admin'], ...] para el frontend.
     *
     * @return array<int, array{value: string, label: string}>
     */
    private function clientRoleOptions(Application $application): array
    {
        return collect($application->roles())
            ->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])
            ->values()
            ->all();
    }

    /**
     * Fase 4: datos de la reserva para el frontend, o null si está libre.
     * Mandamos "segundos restantes" en vez de solo la hora, para que la cuenta
     * regresiva no dependa de que el reloj del navegador esté bien puesto.
     *
     * @return array{by: string, mine: bool, until: string, seconds_left: int}|null
     */
    private function lockInfo(EnvironmentFeature $state, User $viewer): ?array
    {
        if (! $state->isLocked()) {
            return null;
        }

        return [
            'by' => $state->lockedBy->name ?? 'Otro usuario', // ?? también cubre un usuario borrado
            'mine' => $state->locked_by === $viewer->id,
            'until' => $state->locked_until->toIso8601String(),
            'seconds_left' => (int) max(0, now()->diffInSeconds($state->locked_until)),
        ];
    }

    /**
     * Fase 4: arma un error de validación explicando por qué no se pudo guardar.
     */
    private function conflictError(EnvironmentFeature $current, User $user, int $sentVersion): ValidationException
    {
        if ($current->version !== $sentVersion) {
            return ValidationException::withMessages([
                'version' => "Alguien guardó otra versión mientras editabas (tú tenías la v{$sentVersion}, "
                    ."ahora es la v{$current->version}). Cierra y vuelve a abrir el flag para ver los datos actuales.",
            ]);
        }

        return ValidationException::withMessages([
            'version' => $current->isLocked() && ! $current->isLockedBy($user)
                ? 'Tu reserva venció y ahora la tiene otro usuario. Vuelve a intentarlo más tarde.'
                : 'Tu reserva de 5 minutos venció. Cierra y vuelve a abrir el flag.',
        ]);
    }
}
