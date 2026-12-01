<?php

namespace App\Http\Middleware;

use App\Models\ChangeRequest;
use App\Models\Environment;
use App\Models\ErrorReport;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $request->user(),
            ],
            // Propuestas que este usuario puede aprobar: el número junto a "Aprobaciones".
            'pendingApprovals' => fn () => $request->user() ? $this->pendingApprovals($request->user()) : 0,
            // Errores abiertos: el número junto a "Errores" (solo para quien los resuelve).
            'openErrors' => fn () => $request->user()?->can('viewAll', ErrorReport::class) ? ErrorReport::open()->count() : 0,
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }

    private function pendingApprovals(User $user): int
    {
        $environments = Environment::pluck('key')
            ->filter(fn (string $key) => $user->role->canEditEnvironment($key));

        return ChangeRequest::pending()->whereRelation('environment', fn ($query) => $query->whereIn('key', $environments))->count();
    }
}
