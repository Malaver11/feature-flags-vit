<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\Application;
use App\Models\ApplicationToken;
use App\Models\Environment;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Phar;
use PharData;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;
use ZipArchive;

/**
 * Página "Aplicaciones": los sistemas conectados al portal.
 *
 * Un Admin o Developer crea la aplicación y el portal le genera un token, que se
 * pone en el .env del sistema junto con el paquete flags-portal/client. La
 * aplicación queda pendiente y no recibe flags hasta que un Admin la aprueba.
 *
 * Cada token es de un ambiente (ver ApplicationToken): el de desarrollo va en el
 * .env de las máquinas de desarrollo, el de producción en el servidor de producción.
 */
class ApplicationController extends Controller
{
    /** Cómo se agrupan los módulos, el primero es el de siempre. */
    public const LARAVEL_MODES = ['url', 'controller', 'carpeta'];

    public const PHP_MODES = ['pages', 'controller', 'carpeta'];

    /**
     * GET /applications
     */
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Application::class);

        $user = $request->user();
        $environments = Environment::orderBy('sort_order')->get();

        $applications = Application::with('approvedBy:id,name', 'tokens')
            ->withCount('features')
            ->orderByRaw("status = 'pending' desc") // las pendientes primero
            ->orderBy('name')
            ->get()
            ->map(fn (Application $app) => [
                'key' => $app->key,
                'name' => $app->name,
                'status' => $app->status,
                'roles' => array_values($app->roles()),
                'declared_flags' => count($app->declaredFlagKeys()),
                'features_count' => $app->features_count,
                'approved_by' => $app->approvedBy?->name,
                'approved_at' => $app->approved_at?->format('Y-m-d H:i'),
                'last_seen_at' => $app->last_seen_at?->diffForHumans(),
                'can_approve' => $user->can('approve', $app),
                'can_delete' => $user->can('delete', $app),
                // Un token por ambiente: si existe, cuándo se usó y si se puede generar.
                'tokens' => $environments->map(function (Environment $environment) use ($app, $user) {
                    $token = $app->tokens->firstWhere('environment_id', $environment->id);

                    return [
                        'environment' => $environment->key,
                        'name' => $environment->name,
                        'exists' => $token !== null,
                        'last_used_at' => $token?->last_used_at?->diffForHumans(),
                        'can_issue' => $user->can('issueToken', [$app, $environment]),
                    ];
                })->values(),
            ]);

        return Inertia::render('applications/Index', [
            'applications' => $applications,
            'canCreate' => $user->can('create', Application::class),
            // Ambientes para los que quien crea la aplicación puede pedir su primer token.
            'environments' => $environments
                ->filter(fn (Environment $environment) => $user->can('issueToken', [new Application, $environment]))
                ->map(fn (Environment $environment) => ['key' => $environment->key, 'name' => $environment->name])
                ->values(),
            // Para las instrucciones de conexión.
            'portalUrl' => config('app.url'),
            // Solo el Admin: las eliminadas y hasta cuándo salen en los filtros.
            'deleted' => $user->role === Role::Admin ? $this->deletedApplications() : null,
        ]);
    }

    /**
     * PATCH /applications/settings (solo Admin)
     * Días que una aplicación eliminada sigue en los filtros del Tablero, el Historial
     * y Problemas. No borra nada: su historial se conserva.
     */
    public function updateSettings(Request $request): RedirectResponse
    {
        abort_unless($request->user()->role === Role::Admin, 403);

        $days = (int) $request->validate([
            'deleted_visible_days' => ['required', 'integer', 'min:0', 'max:3650'],
        ], [
            'deleted_visible_days.required' => 'Indica cuántos días.',
            'deleted_visible_days.max' => 'Como mucho 3650 días (10 años).',
        ])['deleted_visible_days'];

        Setting::put(Application::DELETED_VISIBLE_DAYS_SETTING, (string) $days);

        Inertia::flash('toast', ['type' => 'success', 'message' => $days === 0
            ? 'Las aplicaciones eliminadas ya no salen en los filtros. Su historial se conserva.'
            : "Las aplicaciones eliminadas saldrán en los filtros durante {$days} días. Su historial se conserva."]);

        return back();
    }

    /**
     * @return array{days: int, applications: list<array{name: string, deleted_at: string, visible_until: string, visible: bool}>}
     */
    private function deletedApplications(): array
    {
        $days = Application::deletedVisibleDays();

        return [
            'days' => $days,
            'applications' => array_values(Application::onlyTrashed()->latest('deleted_at')->get()
                ->map(function (Application $app) use ($days) {
                    $until = $app->deleted_at->copy()->addDays($days);

                    return [
                        'name' => $app->name,
                        'deleted_at' => $app->deleted_at->format('d/m/Y'),
                        'visible_until' => $until->format('d/m/Y'),
                        'visible' => $until->isFuture(),
                    ];
                })->all()),
        ];
    }

    /**
     * POST /applications
     * Crea la aplicación (pendiente) y muestra el token de un ambiente UNA sola vez.
     * Por defecto, desarrollo: los de los demás ambientes se generan después.
     */
    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', Application::class);

        // Si no se indica la key, se saca del nombre: "Almacén Central" -> "almacen-central".
        $request->merge(['key' => $request->input('key') ?: Str::slug((string) $request->input('name'))]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'key' => ['required', 'string', 'max:50', 'regex:/^[a-z0-9-]+$/', Rule::unique('applications', 'key')],
            'environment' => ['nullable', 'string', Rule::exists('environments', 'key')],
        ], [
            'key.unique' => 'Ya existe una aplicación con esa key.',
            'key.regex' => 'La key solo admite minúsculas, números y guiones.',
        ]);

        $environment = Environment::where('key', $data['environment'] ?? 'development')->firstOrFail();
        $application = new Application(['key' => $data['key'], 'name' => $data['name']]);
        Gate::authorize('issueToken', [$application, $environment]);

        $application->save();
        $token = $application->issueToken($environment, $request->user());

        return $this->showToken($application, $environment, $token, "\"{$application->name}\" creada.");
    }

    /**
     * POST /applications/{application}/token  (environment=production)
     * Genera el token de un ambiente. Si ya tenía uno, el anterior deja de valer;
     * los de los otros ambientes y la aprobación no cambian.
     */
    public function issueToken(Request $request, Application $application): RedirectResponse
    {
        $data = $request->validate([
            'environment' => ['required', 'string', Rule::exists('environments', 'key')],
        ]);
        $environment = Environment::where('key', $data['environment'])->firstOrFail();

        Gate::authorize('issueToken', [$application, $environment]);

        $replaced = $application->tokens()->where('environment_id', $environment->id)->exists();
        $token = $application->issueToken($environment, $request->user());

        return $this->showToken($application, $environment, $token, $replaced
            ? "Token nuevo de {$environment->name}: el anterior ya no funciona."
            : "Token de {$environment->name} generado.");
    }

    /**
     * GET /applications/{application}/connection?environment=development
     * Para el diálogo del token recién generado: si el sistema ya usó ese token y qué ha
     * enviado (módulos y roles). El diálogo lo pregunta cada pocos segundos y marca los pasos.
     */
    public function connection(Request $request, Application $application): JsonResponse
    {
        Gate::authorize('create', Application::class);

        $environment = Environment::where('key', (string) $request->query('environment'))->firstOrFail();
        $token = $application->tokens()->where('environment_id', $environment->id)->first();
        $connected = $token?->last_used_at !== null;

        return response()->json([
            'connected' => $connected,
            'last_used_at' => $token?->last_used_at?->diffForHumans(),
            // Lo que el sistema informó (solo cuenta si ya se conectó con este token).
            'modules' => $connected ? count($application->manifest['flags'] ?? []) : 0,
            'roles' => $connected ? array_values($application->roles()) : [],
            'approved' => $application->status === Application::STATUS_APPROVED,
        ]);
    }

    /**
     * POST /applications/{application}/package
     * Zip con todo lo necesario para conectar el sistema, con la URL y el token ya puestos:
     * - type=laravel: el paquete cliente, instalar.php (con instalar.bat e instalar.sh para
     *   abrirlo con doble clic), INSTALAR.md y flags.env.
     * - type=php (PHP sin framework): un solo flags.php, que se carga con una línea, e INSTALAR.md.
     *
     * El token lo envía el navegador (lo acaba de mostrar el diálogo): el portal no lo
     * guarda, solo comprueba que corresponde a esta aplicación.
     */
    public function package(Request $request, Application $application): BinaryFileResponse
    {
        Gate::authorize('create', Application::class);

        $data = $request->validate([
            'token' => ['required', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(['laravel', 'php'])],
            // Cómo se agrupan los módulos (ver flags-client/README.md). Cada tipo tiene los suyos.
            'by' => ['nullable', Rule::in(($request->input('type') === 'php') ? self::PHP_MODES : self::LARAVEL_MODES)],
            // Carpeta del sistema en su máquina (opcional): el instalador va directo a ella.
            'path' => ['nullable', 'string', 'max:500'],
        ]);
        $token = (string) $data['token'];
        $applicationToken = ApplicationToken::findByToken($token);

        if (! $applicationToken || $applicationToken->application_id !== $application->id) {
            throw ValidationException::withMessages(['token' => 'El token no corresponde a esta aplicación.']);
        }
        $environment = $applicationToken->environment;

        $source = realpath((string) config('flags.client_package_path'));
        abort_unless($source && is_file($source.'/composer.json'), 500, 'No se encuentra el paquete cliente: la carpeta flags-client del portal no está (revisar FLAGS_CLIENT_PATH en el .env).');

        $url = $this->portalUrl($request);
        $files = ($data['type'] ?? 'laravel') === 'php'
            ? $this->standaloneClientFiles($source, $application, $environment, $token, $url, $data['by'] ?? 'pages')
            : $this->laravelPackageFiles($source, $application, $environment, $token, $url, $data['by'] ?? 'url', trim((string) ($data['path'] ?? '')));

        $zipPath = self::writeZip($files);

        return response()->download($zipPath, "conexion-{$application->key}.zip")->deleteFileAfterSend();
    }

    /**
     * POST /applications/{application}/approve
     * Desde ahora recibe sus flags; se crean los que declaró y aún no existían.
     */
    public function approve(Request $request, Application $application): RedirectResponse
    {
        Gate::authorize('approve', $application);

        $application->approve($request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => "\"{$application->name}\" aprobada."]);

        return back();
    }

    /**
     * POST /applications/{application}/revoke
     * Deja de recibir flags (usa sus valores por defecto). Sus flags se conservan.
     */
    public function revoke(Application $application): RedirectResponse
    {
        Gate::authorize('revoke', $application);

        $application->revoke();

        Inertia::flash('toast', ['type' => 'success', 'message' => "\"{$application->name}\" ya no recibe flags."]);

        return back();
    }

    /**
     * DELETE /applications/{application}
     * Ver Application::remove(): si tiene historial se conserva oculta.
     */
    public function destroy(Application $application): RedirectResponse
    {
        Gate::authorize('delete', $application);

        $name = $application->name;
        $message = $application->remove()
            ? "\"{$name}\" eliminada."
            : "\"{$name}\" eliminada. Su historial se conserva.";

        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }

    /**
     * @return array<string, string> ruta dentro del zip => contenido
     */
    private function laravelPackageFiles(string $source, Application $application, Environment $environment, string $token, string $url, string $by, string $path = ''): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($source) + 1));
            if (! preg_match('#^(vendor|node_modules|\.git|standalone|installer|tests)(/|$)|^composer\.lock$#', $relative)) {
                $files['flags-client/'.$relative] = (string) file_get_contents($file->getPathname());
            }
        }

        $env = "FLAGS_URL={$url}\nFLAGS_TOKEN={$token}\n"
            ."# Módulos: url (por la dirección), controller (cada controller) o carpeta (carpeta del controller).\n"
            ."FLAGS_MODULES_BY={$by}\n"
            .self::environmentHint($environment);
        $files['flags.env'] = $env;

        // Instalador: hace los pasos de INSTALAR.md solo (php instalar.php desde el sistema).
        $installer = @file_get_contents($source.'/installer/instalar.php');
        abort_if($installer === false, 500, 'No se encuentra installer/instalar.php en la carpeta flags-client del portal.');
        $files['instalar.php'] = $installer;
        // Para el instalador (no va al .env del sistema): con qué aplicación y ambiente se
        // conecta, para la confirmación, y la carpeta del sistema si se indicó.
        $files['instalar.json'] = json_encode([
            'aplicacion' => $application->name,
            'ambiente' => $environment->name,
            'carpeta' => $path !== '' ? $path : null,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
        // Doble clic: instalar.bat (Windows, con saltos de línea de Windows) e instalar.sh (Linux).
        foreach (['instalar.bat', 'instalar.sh'] as $launcher) {
            $contents = @file_get_contents($source.'/installer/'.$launcher);
            abort_if($contents === false, 500, "No se encuentra installer/{$launcher} en la carpeta flags-client del portal.");
            $files[$launcher] = $launcher === 'instalar.bat'
                ? str_replace("\n", "\r\n", str_replace("\r\n", "\n", $contents))
                : $contents;
        }
        $files['INSTALAR.md'] = view('applications.install', [
            'application' => $application,
            'environment' => $environment,
            'env' => $env,
            'by' => $by,
            'path' => $path,
        ])->render();

        return $files;
    }

    /**
     * standalone/flags.php del paquete con la URL, el token y su ambiente en su configuración.
     *
     * @return array<string, string>
     */
    private function standaloneClientFiles(string $source, Application $application, Environment $environment, string $token, string $url, string $by): array
    {
        $template = @file_get_contents($source.'/standalone/flags.php');
        abort_if($template === false, 500, 'No se encuentra standalone/flags.php en la carpeta flags-client del portal.');

        return [
            'flags.php' => strtr($template, [
                "'__FLAGS_URL__'" => var_export($url, true),
                "'__FLAGS_TOKEN__'" => var_export($token, true),
                "'environment' => 'development'," => "'environment' => ".var_export($environment->key, true).',',
                "'by' => 'pages'," => "'by' => ".var_export($by, true).',',
            ]),
            'INSTALAR.md' => view('applications.install-php', [
                'application' => $application,
                'environment' => $environment,
                'url' => $url,
                'by' => $by,
            ])->render(),
        ];
    }

    /**
     * Dirección del portal que se pone en el zip (FLAGS_URL). Por orden:
     * 1. FLAGS_PUBLIC_URL del .env, si está.
     * 2. APP_URL, salvo que sea localhost y al portal se haya entrado por otra dirección
     *    (http://192.168.1.20:8000): entonces esa, porque "localhost" en otra máquina
     *    sería ella misma y el sistema no encontraría el portal.
     */
    private function portalUrl(Request $request): string
    {
        $public = trim((string) config('flags.public_url'));
        if ($public !== '') {
            return rtrim($public, '/');
        }

        $appUrl = rtrim((string) config('app.url'), '/');
        $loopback = fn (string|false|null $host) => in_array(strtolower((string) $host), ['localhost', '127.0.0.1', '::1', '[::1]', '0.0.0.0'], true);

        if ($appUrl === '' || ($loopback(parse_url($appUrl, PHP_URL_HOST)) && ! $loopback($request->getHost()))) {
            return $request->getSchemeAndHttpHost();
        }

        return $appUrl;
    }

    /**
     * Escribe el zip en un archivo temporal. Usa la extensión zip de PHP y, si el
     * servidor no la tiene, Phar (viene con PHP): así la descarga no depende de ella.
     *
     * @param  array<string, string>  $files
     */
    private static function writeZip(array $files): string
    {
        $base = tempnam(sys_get_temp_dir(), 'flags-');
        abort_if($base === false, 500, 'No se pudo crear el zip: la carpeta temporal del servidor no permite escribir.');

        if (class_exists(ZipArchive::class)) {
            $zip = new ZipArchive;
            abort_unless($zip->open($base, ZipArchive::OVERWRITE) === true, 500, 'No se pudo crear el zip en la carpeta temporal del servidor.');
            foreach ($files as $name => $contents) {
                $zip->addFromString($name, $contents);
                if (str_ends_with($name, '.sh')) {
                    // Ejecutable al descomprimir (rwxr-xr-x): se abre con doble clic en Linux.
                    $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0100755 << 16);
                }
            }
            $zip->close();

            return $base;
        }

        abort_unless(class_exists(PharData::class), 500, 'No se pudo crear el zip: PHP no tiene la extensión zip ni phar. Instalar php-zip en el servidor del portal.');

        @unlink($base);
        $path = $base.'.zip'; // PharData decide el formato por la extensión
        try {
            $zip = new PharData($path, 0, null, Phar::ZIP);
            foreach ($files as $name => $contents) {
                $zip->addFromString($name, $contents);
            }
            unset($zip);
        } catch (Throwable $e) {
            report($e);
            abort(500, 'No se pudo crear el zip: '.$e->getMessage());
        }

        return $path;
    }

    /**
     * El token viaja como dato "flash": solo existe en la respuesta siguiente y
     * no queda guardado en ningún sitio (en la base solo está su hash).
     */
    private function showToken(Application $application, Environment $environment, string $token, string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);
        Inertia::flash('newToken', [
            'name' => $application->name,
            'key' => $application->key,
            'environment' => $environment->key,
            'environment_name' => $environment->name,
            'token' => $token,
            'hint' => self::environmentHint($environment),
        ]);

        return back();
    }

    /**
     * Líneas para el .env que explican de qué ambiente es el token. El paquete deduce
     * el ambiente de APP_ENV (production -> production, staging -> staging, el resto
     * -> development) y el portal rechaza la consulta si no coincide con el del token.
     */
    private static function environmentHint(Environment $environment): string
    {
        $appEnv = $environment->key === 'development' ? 'local' : $environment->key;

        return "# Token de {$environment->name}: solo sirve en un sistema con APP_ENV={$appEnv}.\n"
            ."# Si este servidor usa otro APP_ENV, descomenta la línea siguiente:\n"
            ."# FLAGS_ENVIRONMENT={$environment->key}\n";
    }
}
