<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Services\BackupSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Página "Copias de seguridad" (solo Admin): las copias que hay, hacer una al momento,
 * descargarlas y elegir a qué hora se hace la diaria y cuántos días se conservan.
 *
 * Restaurar no se hace desde aquí (un clic equivocado borraría la base): ver GUIA.md.
 */
class BackupController extends Controller
{
    public function __construct(private BackupSettings $settings) {}

    /**
     * GET /backups
     */
    public function index(Request $request): Response
    {
        $this->authorizeAdmin($request);

        return Inertia::render('backups/Index', [
            'backups' => collect($this->settings->backups())->map(fn (array $backup) => [
                'name' => $backup['name'],
                'size' => $backup['size'],
                'created_at' => $backup['created_at']->toIso8601String(), // la vista la muestra en la hora del navegador
            ]),
            'settings' => [
                'at' => $this->settings->at(),
                'timezone' => $this->settings->timezone(),
                'keep_days' => $this->settings->keepDays(),
                'next_run' => $this->settings->nextRun()->toIso8601String(),
            ],
        ]);
    }

    /**
     * PATCH /backups/settings
     */
    public function update(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $data = $request->validate([
            'at' => ['required', 'date_format:H:i'],
            'timezone' => ['required', 'timezone:all'],
            'keep_days' => ['required', 'integer', 'min:1', 'max:365'],
        ]);

        $this->settings->save($data['at'], $data['timezone'], (int) $data['keep_days']);

        Inertia::flash('toast', ['type' => 'success', 'message' => "La copia diaria se hará a las {$data['at']}."]);

        return to_route('backups.index');
    }

    /**
     * POST /backups: hace una copia ahora (la misma que la diaria).
     */
    public function store(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $ok = Artisan::call('flags:backup') === 0;

        Inertia::flash('toast', $ok
            ? ['type' => 'success', 'message' => 'Copia hecha.']
            : ['type' => 'error', 'message' => trim(Artisan::output()) ?: 'No se pudo hacer la copia.']);

        return to_route('backups.index');
    }

    /**
     * GET /backups/{name}: descarga una copia. Solo las de la lista: el nombre no
     * puede salir de la carpeta de copias.
     */
    public function download(Request $request, string $name): BinaryFileResponse
    {
        $this->authorizeAdmin($request);

        abort_unless(collect($this->settings->backups())->contains('name', $name), 404);

        return response()->download(config('flags.backup.path').'/'.$name);
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()->role === Role::Admin, 403);
    }
}
