<?php

/**
 * Conexión con el portal de feature flags para sistemas PHP SIN framework.
 *
 * Instalación: copiar este archivo en la raíz del sistema y agregar UNA línea al
 * principio de un archivo que carguen todas las páginas (por ejemplo conexion.php):
 *
 *     require_once __DIR__ . '/flags.php';
 *
 * Si no hay un archivo común, se puede cargar en todas las páginas sin tocar el código,
 * con una línea en el .htaccess (Apache con mod_php):
 *
 *     php_value auto_prepend_file "/ruta/completa/del/sistema/flags.php"
 *
 * Qué hace solo:
 * - Cada página .php es un módulo, encendido: productos.php, eliminar_producto.php y
 *   lista_productos.php van a "modulo-producto". Las carpetas son módulos y sus páginas,
 *   submódulos: inventario/kardex.php va a "modulo-inventario-kardex", dentro de
 *   "modulo-inventario" (si se apaga el módulo, se apagan sus submódulos). Al conectarse (con la primera visita
 *   o con "php flags.php") recorre las páginas del sistema y el portal conoce todos
 *   sus módulos. Si en el portal se apaga uno, sus páginas muestran "Función no
 *   disponible" (el texto se cambia en CONFIG).
 * - En el código se pueden usar flags propios, que aparecen solos en el portal:
 *       if (Flags::enabled('nuevo-reporte')) { ... }
 * - Si el portal no responde o la aplicación aún no está aprobada, cada flag vale su
 *   valor por defecto y los módulos siguen encendidos.
 * - Si en el portal se programa un corte "avisando a los usuarios", antes del corte
 *   las páginas muestran un aviso ("no estará disponible hoy de 9:00 a 13:00") y,
 *   durante el corte, "Función no disponible" dice cuándo vuelve.
 *
 * - Con 'by' => 'controller' (en CONFIG), solo cuentan los controllers: cada controller es
 *   un módulo y cada una de sus funciones, un submódulo que se puede apagar por separado.
 *
 * Comprobar la conexión desde la terminal:   php flags.php
 *
 * Requiere PHP 8.3 o superior. En un PHP más antiguo no se conecta: todo usa sus
 * valores por defecto y el sistema funciona igual que antes.
 */

namespace FlagsPortal {

    /*
     * ============================ CONFIGURACIÓN ============================
     * El portal ya puso la dirección y el token. Todo lo demás es opcional.
     */
    const CONFIG = [

        // Dirección del portal y token de esta aplicación (se ve una sola vez al crearla).
        'url' => '__FLAGS_URL__',
        'token' => '__FLAGS_TOKEN__',

        // Ambiente del portal que se consulta: development, staging o production.
        'environment' => 'development',

        // Clave de $_SESSION con el id del usuario que inició sesión.
        // null = se busca sola entre: idUser, id_usuario, user_id, usuario_id, id, usuario, user.
        'user' => null,

        // Clave de $_SESSION con el rol del usuario. Con ella, en el portal se puede
        // encender un flag solo para ciertos roles. null = se busca sola entre: rol, role,
        // perfil, id_rol, rol_id, idRol, id_perfil, perfil_id, cargo, tipo_usuario, nivel.
        // false = no se envían roles.
        'role' => null,

        // OPCIONAL. Nombres legibles de los roles: ['1' => 'Administrador'].
        'roles' => [],

        // OPCIONAL. Claves de $_SESSION con el email y el nombre del usuario. Se envían al
        // portal para que en un flag se pueda elegir a usuarios concretos con un buscador
        // (el portal anota a cada usuario que consulta). null = se buscan solas (email,
        // correo, mail...; nombre, name, nombre_usuario...). false = no se envían.
        'email' => null,
        'name' => null,

        // OPCIONAL. Flags con nombre, descripción y valor por defecto:
        //   'nuevo-reporte' => ['name' => 'Nuevo reporte', 'description' => '...', 'default' => false],
        // No hace falta declararlos: cualquier Flags::enabled('x') se informa solo al portal.
        'flags' => [],

        // Módulos detectados a partir de las páginas. false = no hay módulos.
        'modules' => true,

        // De dónde salen los módulos:
        //   'pages'      -> de las páginas y carpetas (lo que se explica arriba).
        //   'controller' -> SOLO de los controllers: cada clase VentasController (o cualquier
        //                   clase dentro de una carpeta controllers/ o controladores/) es un
        //                   módulo y cada una de sus funciones públicas, un submódulo:
        //                   VentasController::anular -> "modulo-ventas" › "modulo-ventas-anular".
        //                   Las páginas sueltas no se leen. Para saber qué controller y qué
        //                   función atiende cada visita se mira la URL:
        //                     index.php?controller=ventas&action=anular   (parámetros, ver abajo)
        //                     /ventas/anular  o  index.php/ventas/anular   (URL amigables)
        //                     controllers/VentasController.php?action=anular
        //                   Si el sistema decide el controller de otra forma, llamar en su router:
        //                     Flags::controller('Ventas', 'anular');
        'by' => 'pages',

        // Solo con 'by' => 'controller': nombre del parámetro de la URL con el controller y
        // con la función. null = se buscan solos entre controller, controlador, ctrl, c,
        // modulo, module, mod, m (controller) y action, accion, metodo, method, funcion,
        // function, act, a, op, opcion (función).
        'controller_param' => null,
        'action_param' => null,

        // Páginas (sin .php) que no son un módulo, por ejemplo ['chart', 'ajax'].
        // La portada y el inicio de sesión (index, login, salir...) se ignoran siempre.
        'ignore' => [],

        // Submódulos: la página dentro de su carpeta (inventario/kardex.php ->
        // "Inventario › Kardex"). false = cada carpeta es un módulo, sin submódulos.
        'submodules' => true,

        // Carpetas que solo agrupan páginas y no son un módulo: con 'src', src/ventas/lista.php
        // va al módulo "venta". Se suman a las de siempre (src, app, public, pages, paginas,
        // vistas, views, modulos, modules, admin, panel, sistema).
        'group_dirs' => [],

        // Páginas (sin .php) que van a un módulo concreto: ['generar' => 'venta'].
        'map' => [],

        // Aviso al entrar en un módulo apagado en el portal (responde 503, el código de
        // "en mantenimiento"; en peticiones AJAX, JSON con el mismo mensaje).
        'disabled_title' => 'Función no disponible',
        'disabled_message' => 'Esta sección está desactivada por el momento, por mantenimiento o porque aún no está habilitada. Vuelve a intentarlo más tarde.',

        // Aviso de los cortes programados en el portal, al final de las páginas.
        // false = sin aviso (para mostrarlo con el diseño propio: Flags::upcoming()).
        'notice_banner' => true,

        // Segundos que se guarda la respuesta del portal.
        'cache_ttl' => 30,

        // Segundos máximos de espera al portal antes de darlo por caído.
        'timeout' => 2,
    ];

    /*
     * ====================== No hace falta tocar nada más ======================
     */

    class Flags
    {
        public const PREFIX = 'modulo-';

        /**
         * Páginas que NUNCA son módulos: apagarlas podría dejar a todos sin entrar,
         * o romper otras pantallas (ajax.php suele servir a varias).
         */
        public const ALWAYS_IGNORED = [
            'index', 'login', 'logout', 'salir', 'cerrar-sesion', 'registro', 'register',
            'recuperar', 'password', 'flags', 'ajax',
        ];

        /** Carpetas que no se recorren al buscar páginas. */
        public const SKIP_DIRS = ['vendor', 'node_modules'];

        /** Carpetas que solo agrupan páginas: no son un módulo (ver CONFIG['group_dirs']). */
        public const GROUP_DIRS = [
            'src', 'app', 'public', 'pages', 'paginas', 'vistas', 'views', 'modulos', 'modules',
            'admin', 'panel', 'sistema',
        ];

        /** Claves de $_SESSION donde se busca el rol si CONFIG['role'] es null. */
        public const ROLE_KEYS = [
            'rol', 'role', 'perfil', 'id_rol', 'rol_id', 'idRol', 'id_perfil', 'perfil_id', 'idPerfil',
            'cargo', 'tipo_usuario', 'nivel',
        ];

        /** Primeras palabras que indican una acción sobre el módulo: eliminar_producto -> producto. */
        public const ACTIONS = [
            'lista', 'listar', 'listado', 'ver', 'nuevo', 'nueva', 'crear', 'agregar', 'registrar',
            'editar', 'modificar', 'actualizar', 'guardar', 'eliminar', 'borrar', 'gestionar',
            'buscar', 'generar', 'detalle', 'reporte', 'exportar', 'importar', 'imprimir', 'descargar',
            'consultar', 'procesar', 'ajax',
        ];

        /** Carpetas cuyas clases son controllers aunque no se llamen XxxController. */
        public const CONTROLLER_DIRS = ['controllers', 'controller', 'controladores', 'controlador'];

        /** Parámetros de la URL con el nombre del controller (si CONFIG['controller_param'] es null). */
        public const CONTROLLER_PARAMS = ['controller', 'controlador', 'ctrl', 'c', 'modulo', 'module', 'mod', 'm'];

        /** Parámetros de la URL con el nombre de la función (si CONFIG['action_param'] es null). */
        public const ACTION_PARAMS = ['action', 'accion', 'metodo', 'method', 'funcion', 'function', 'act', 'a', 'op', 'opcion'];

        /** Nombres en el portal de las funciones típicas de un controller. */
        public const METHOD_LABELS = [
            'index' => 'Listado', 'create' => 'Formulario de alta', 'store' => 'Guardar nuevo',
            'show' => 'Ver detalle', 'edit' => 'Formulario de edición', 'update' => 'Guardar cambios',
            'destroy' => 'Eliminar', 'delete' => 'Eliminar',
        ];

        /** Respuestas ya pedidas en esta petición, por usuario y rol. */
        private static $results = [];

        /** Flags y roles que el portal no conoce, para informarle al terminar. */
        private static $pending = ['flags' => [], 'roles' => []];

        /** Flags consultados en esta petición que no se informaron en la última hora. */
        private static $used = [];

        /** false si en esta petición el portal no respondió o rechazó el token. */
        private static $canReport = true;

        /** Módulo y submódulo de la página actual, por key: ['modulo-venta' => ['key' => ..., 'name' => ..., ...]] */
        private static $modules = [];

        private static $guarded = false;

        /**
         * ¿Está activo el flag para el usuario actual?
         *
         * @param  bool|null  $default  valor si el portal no responde o aún no tiene el flag
         */
        public static function enabled(string $key, ?bool $default = null): bool
        {
            $flags = self::status()['flags'];

            // Para que el portal sepa qué flags no usa nadie (una vez por hora cada uno).
            if (! isset(self::$used[$key]) && self::cacheGet(self::usedKey($key)) === null) {
                self::$used[$key] = true;
            }

            if (array_key_exists($key, $flags)) {
                return $flags[$key];
            }

            $default = $default ?? (bool) (CONFIG['flags'][$key]['default'] ?? false);

            // El portal no lo conoce (o no respondió): se le informará al terminar.
            self::remember('flags', $key, self::$modules[$key] ?? ['key' => $key, 'default' => $default]);

            return $default;
        }

        public static function disabled(string $key, ?bool $default = null): bool
        {
            return ! self::enabled($key, $default);
        }

        /**
         * Respuesta del portal para el usuario actual, útil para diagnosticar.
         */
        public static function status(): array
        {
            $session = self::session();
            $user = self::userId($session);
            $role = self::role($session);

            if (! isset(self::$results["{$user}|{$role}"])) {
                self::$results["{$user}|{$role}"] = self::fetch($user, $role, self::userEmail($session), self::userName($session));
            }

            return self::$results["{$user}|{$role}"];
        }

        /**
         * Cortes programados que hay que anunciar ya a este usuario: el aviso empezó,
         * el corte aún no, y el flag le llega.
         *
         * @return list<array{key: string, name: string, off_from: int, back_at: int|null}>  horas en timestamp
         */
        public static function upcoming(): array
        {
            $status = self::status();
            $upcoming = [];

            foreach ($status['notices'] as $key => $notice) {
                $from = strtotime((string) ($notice['notice_from'] ?? ''));
                $off = strtotime((string) ($notice['off_from'] ?? ''));
                $flag = isset($status['flags'][$key]) ? $status['flags'][$key] : true;

                if (! $from || ! $off || time() < $from || time() >= $off || ! $flag) {
                    continue;
                }

                $back = strtotime((string) ($notice['back_at'] ?? ''));
                $upcoming[] = [
                    'key' => (string) $key,
                    'name' => (string) ($notice['name'] ?? $key),
                    'off_from' => $off,
                    'back_at' => $back ?: null,
                ];
            }

            return $upcoming;
        }

        /**
         * Cuándo vuelve (timestamp) un flag apagado por un corte programado con aviso, o null.
         */
        public static function backAt(string $key): ?int
        {
            $notices = self::status()['notices'];
            $back = strtotime((string) ($notices[$key]['back_at'] ?? ''));

            return $back && $back > time() ? $back : null;
        }

        /**
         * Key del módulo más concreto al que pertenece una página (el submódulo si lo
         * tiene), o null si no es un módulo.
         *   /productos.php, /eliminar_producto.php  ->  "modulo-producto"
         *   /inventario/kardex.php                  ->  "modulo-inventario-kardex"
         */
        public static function moduleFor(string $script): ?string
        {
            $modules = self::modulesFor($script);

            return $modules ? array_key_last($modules) : null;
        }

        /**
         * Módulo y, si lo hay, submódulo de una página, primero el padre:
         *   ['modulo-inventario' => [...], 'modulo-inventario-kardex' => [..., 'parent' => 'modulo-inventario']]
         *
         * @return array<string, array{key: string, name: string, default: bool, parent: string|null}>
         */
        public static function modulesFor(string $script): array
        {
            $levels = self::moduleWords($script);
            $modules = [];
            $parent = null;
            foreach ($levels as $i => $words) {
                $key = self::PREFIX.implode('-', $i === 0 ? $words : array_merge($levels[0], $words));
                $modules[$key] = [
                    'key' => $key,
                    'name' => $i === 0
                        ? 'Módulo '.implode(' ', $words)
                        : 'Submódulo '.implode(' ', $levels[0]).' › '.implode(' ', $words),
                    'default' => true,
                    'parent' => $parent,
                ];
                $parent = $key;
            }

            return $modules;
        }

        /**
         * Se ejecuta al cargar este archivo: si la página es de un módulo apagado
         * en el portal (o de un submódulo, o su módulo lo está), muestra "Función no
         * disponible" y no sigue.
         */
        public static function guard(): void
        {
            if (self::$guarded || PHP_SAPI === 'cli' || ! self::active()) {
                return;
            }
            self::$guarded = true;

            register_shutdown_function([self::class, 'report']);

            $script = (string) ($_SERVER['SCRIPT_FILENAME'] ?? '');

            if (self::byController()) {
                [$controller, $method] = self::requestedController($script);
                self::$modules = $controller !== null ? self::controllerModules($controller, $method) : [];
            } else {
                // Sin descripción: la pone scan() con todas las páginas del módulo.
                self::$modules = self::modulesFor($script);
            }

            self::block($script);
            self::announce();
        }

        /**
         * Para sistemas con su propio router: comprueba un controller y su función y,
         * si están apagados en el portal, muestra "Función no disponible" y no sigue.
         * Llamarlo justo antes de ejecutar el controller:
         *   Flags::controller('Ventas', 'anular');   // o 'VentasController', 'ventas_controller'...
         * Solo hace algo con CONFIG['by'] = 'controller'.
         */
        public static function controller(string $controller, ?string $method = null): void
        {
            if (PHP_SAPI === 'cli' || ! self::active() || ! self::byController()) {
                return;
            }
            $found = self::findController($controller);
            if ($found === null) {
                return;
            }

            self::$modules = self::controllerModules($found, self::findMethod($found, $method));
            self::block((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
        }

        /** Si alguno de los módulos de esta visita está apagado, muestra el aviso y termina. */
        private static function block(string $script): void
        {
            foreach (self::$modules as $key => $module) {
                if (! self::enabled($key, true)) {
                    self::showDisabled($script, $key);
                    exit;
                }
            }
        }

        /**
         * Si hay cortes que anunciar, añade el aviso al final de la página (antes de
         * </body>). Solo si ya se tiene la respuesta del portal (en esta petición o en
         * la caché): las páginas que no son módulos no hacen esperar al portal por esto.
         */
        private static function announce(): void
        {
            if (! (CONFIG['notice_banner'] ?? true)) {
                return;
            }

            $session = self::session();
            if (! self::$results && self::cacheGet(self::cacheKey(self::userId($session), self::role($session))) === null) {
                return;
            }

            $upcoming = self::upcoming();
            if (! $upcoming) {
                return;
            }

            $banner = self::banner($upcoming);
            ob_start(function ($html) use ($banner) {
                $end = strripos($html, '</body>');
                foreach (headers_list() as $header) {
                    if (stripos($header, 'content-type:') === 0 && stripos($header, 'text/html') === false) {
                        return $html; // JSON, PDF, imágenes...
                    }
                }

                return $end === false ? $html : substr($html, 0, $end).$banner.substr($html, $end);
            });
        }

        /**
         * "Función no disponible" en vez de la página del módulo apagado.
         */
        private static function showDisabled(string $script, string $key): void
        {
            $title = (string) (CONFIG['disabled_title'] ?? 'Función no disponible');
            $message = (string) (CONFIG['disabled_message'] ?? 'Esta sección está desactivada por el momento.');
            $backAt = self::backAt($key);

            http_response_code(503);
            header('Cache-Control: no-store');

            $ajax = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
                || strpos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
            if ($ajax) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'message' => $backAt ? $message.' '.self::backText($backAt) : $message,
                    'disabled' => true,
                    'back_at' => $backAt ? date('c', $backAt) : null,
                ], JSON_UNESCAPED_UNICODE);

                return;
            }

            // Inicio del sistema: la carpeta de flags.php vista desde el navegador
            // (/pos/src/productos.php -> /pos/), aunque esté en una subcarpeta del servidor.
            $relative = str_replace('\\', '/', substr((string) realpath($script), strlen(__DIR__)));
            $name = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
            $home = $relative !== '' && substr($name, -strlen($relative)) === $relative
                ? substr($name, 0, -strlen($relative)).'/'
                : '/';

            $e = function (string $text): string {
                return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
            };

            header('Content-Type: text/html; charset=utf-8');
            echo '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8">'
                .'<meta name="viewport" content="width=device-width, initial-scale=1">'
                .'<title>'.$e($title).'</title><style>'
                .':root{--bg:#f6f7f9;--card:#fff;--ink:#1f2328;--muted:#59636e;--line:#d8dee4;--accent:#b45309;--soft:#fef3c7}'
                .'@media (prefers-color-scheme:dark){:root{--bg:#0f1115;--card:#181b21;--ink:#e6e8eb;--muted:#9aa4ae;--line:#2c313a;--accent:#f59e0b;--soft:#3a2a0a}}'
                .'*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;padding:16px;background:var(--bg);color:var(--ink);font-family:system-ui,"Segoe UI",Roboto,sans-serif}'
                .'.card{max-width:440px;width:100%;background:var(--card);border:1px solid var(--line);border-radius:14px;padding:32px 28px;text-align:center}'
                .'.icon{width:56px;height:56px;margin:0 auto 16px;border-radius:50%;background:var(--soft);color:var(--accent);display:grid;place-items:center}'
                .'h1{font-size:1.35rem;margin:0 0 8px}p{margin:0 0 24px;color:var(--muted);line-height:1.5}'
                .'p.back{margin-top:-12px;color:var(--accent);font-weight:600}'
                .'.actions{display:flex;gap:8px;justify-content:center;flex-wrap:wrap}'
                .'a{display:inline-block;padding:9px 16px;border-radius:8px;text-decoration:none;font-size:.95rem;border:1px solid var(--line);color:var(--ink)}'
                .'a.primary{background:var(--ink);color:var(--card);border-color:var(--ink)}'
                .'</style></head><body><main class="card"><div class="icon" aria-hidden="true">'
                .'<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg>'
                .'</div><h1>'.$e($title).'</h1><p>'.$e($message).'</p>'
                .($backAt ? '<p class="back"><span data-flags-text="back" data-back="'.date('c', $backAt).'">'
                    .$e(self::backText($backAt)).'</span></p>'.self::noticeScript() : '')
                .'<div class="actions">'
                .'<a href="javascript:history.back()">Volver</a>'
                .'<a class="primary" href="'.$e($home).'">Ir al inicio</a>'
                .'</div></main></body></html>';
        }

        /*
         * Textos de los avisos. Se arman con la zona horaria de PHP y, en el navegador,
         * noticeScript() los vuelve a escribir con la hora del usuario.
         */

        /** «X» no estará disponible hoy de 9:00 a 13:00. («X» y «Y» no estarán disponibles…) */
        private static function windowText(array $names, int $off, ?int $back): string
        {
            $subject = self::subject($names);

            if ($back === null) {
                return "{$subject} a partir de ".self::when($off).'.';
            }

            return date('Y-m-d', $off) === date('Y-m-d', $back)
                ? "{$subject} ".self::day($off).' de '.date('G:i', $off).' a '.date('G:i', $back).'.'
                : "{$subject} desde ".self::when($off).' hasta '.self::when($back).'.';
        }

        /** "«A» no estará disponible" o "«A», «B» y «C» no estarán disponibles". */
        private static function subject(array $names): string
        {
            $quoted = array_map(function ($name) {
                return "«{$name}»";
            }, $names);
            $last = array_pop($quoted);
            $list = $quoted ? implode(', ', $quoted).' y '.$last : $last;

            return $list.(count($names) > 1 ? ' no estarán disponibles' : ' no estará disponible');
        }

        private static function backText(int $back): string
        {
            return 'Vuelve a estar disponible '.self::when($back).'.';
        }

        /** "hoy a las 13:00", "mañana a la 1:00", "el mar 4 nov a las 9:00" */
        private static function when(int $time): string
        {
            return self::day($time).(date('G', $time) === '1' ? ' a la ' : ' a las ').date('G:i', $time);
        }

        private static function day(int $time): string
        {
            $days = ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb'];
            $months = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sept', 'oct', 'nov', 'dic'];

            if (date('Y-m-d', $time) === date('Y-m-d')) {
                return 'hoy';
            }
            if (date('Y-m-d', $time) === date('Y-m-d', strtotime('+1 day'))) {
                return 'mañana';
            }

            return 'el '.$days[(int) date('w', $time)].' '.date('j', $time).' '.$months[(int) date('n', $time) - 1];
        }

        /**
         * Aviso para el final del <body>, uno por corte; los que se apagan y vuelven a
         * la vez van juntos. Se puede cerrar y no vuelve a salir para ese corte (se
         * recuerda en el navegador).
         */
        private static function banner(array $upcoming): string
        {
            $e = function (string $text): string {
                return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
            };

            $groups = [];
            foreach ($upcoming as $notice) {
                $groups[$notice['off_from'].'|'.$notice['back_at']][] = $notice;
            }

            $items = '';
            foreach ($groups as $group) {
                $names = array_column($group, 'name');
                $notice = $group[0];
                $id = implode(',', array_column($group, 'key')).'|'.date('c', $notice['off_from']);
                $items .= '<div class="flags-notice" data-flags-id="'.$e($id).'">'
                    .'<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/><path d="M3.26 15.33A1 1 0 0 0 4 17h16a1 1 0 0 0 .74-1.67C19.41 13.96 18 12.5 18 8A6 6 0 0 0 6 8c0 4.5-1.41 5.96-2.74 7.33"/></svg>'
                    .'<span data-flags-text="window" data-subject="'.$e(self::subject($names)).'" data-off="'.date('c', $notice['off_from']).'"'
                    .' data-back="'.($notice['back_at'] ? date('c', $notice['back_at']) : '').'">'
                    .$e(self::windowText($names, $notice['off_from'], $notice['back_at'])).'</span>'
                    .'<button type="button" data-flags-close aria-label="Cerrar aviso">&times;</button></div>';
            }

            return '<div id="flags-notices" role="status">'.$items.'</div><style>'
                .'#flags-notices{position:fixed;left:50%;bottom:16px;transform:translateX(-50%);z-index:2147483000;width:max-content;max-width:calc(100% - 32px);display:grid;gap:8px;font:14px/1.4 system-ui,"Segoe UI",Roboto,sans-serif}'
                .'#flags-notices .flags-notice{display:flex;align-items:center;gap:10px;padding:10px 12px 10px 14px;border-radius:10px;border:1px solid #f5d38a;background:#fef3c7;color:#78350f;box-shadow:0 4px 16px rgba(0,0,0,.12)}'
                .'#flags-notices svg{flex-shrink:0}#flags-notices button{margin-left:auto;border:0;background:none;color:inherit;font-size:20px;line-height:1;cursor:pointer;padding:0 4px}'
                .'@media (prefers-color-scheme:dark){#flags-notices .flags-notice{border-color:#78510f;background:#3a2a0a;color:#fde68a}}'
                .'</style>'.self::noticeScript();
        }

        /** Las mismas frases en JavaScript, con la hora del navegador, y el botón de cerrar. */
        private static function noticeScript(): string
        {
            return <<<'HTML'
<script>
(function () {
  var day = new Intl.DateTimeFormat('es', { weekday: 'short', day: 'numeric', month: 'short' });
  var time = new Intl.DateTimeFormat('es', { hour: 'numeric', minute: '2-digit' });
  function same(a, b) { return a.toDateString() === b.toDateString(); }
  function dayText(d) {
    var today = new Date(), tomorrow = new Date(Date.now() + 864e5);
    return same(d, today) ? 'hoy' : same(d, tomorrow) ? 'mañana' : 'el ' + day.format(d).replace(/[.,]/g, '');
  }
  function when(d) { return dayText(d) + (d.getHours() === 1 ? ' a la ' : ' a las ') + time.format(d); }
  document.querySelectorAll('[data-flags-text]').forEach(function (el) {
    var off = el.dataset.off ? new Date(el.dataset.off) : null;
    var back = el.dataset.back ? new Date(el.dataset.back) : null;
    var subject = el.dataset.subject; // "«A» no estará disponible" (o "… no estarán disponibles")
    if (el.dataset.flagsText === 'back') {
      el.textContent = 'Vuelve a estar disponible ' + when(back) + '.';
    } else if (!back) {
      el.textContent = subject + ' a partir de ' + when(off) + '.';
    } else if (same(off, back)) {
      el.textContent = subject + ' ' + dayText(off) + ' de ' + time.format(off) + ' a ' + time.format(back) + '.';
    } else {
      el.textContent = subject + ' desde ' + when(off) + ' hasta ' + when(back) + '.';
    }
  });
  document.querySelectorAll('#flags-notices .flags-notice').forEach(function (notice) {
    var key = 'flags-notice:' + notice.dataset.flagsId;
    try { if (localStorage.getItem(key)) { notice.remove(); return; } } catch (e) {}
    notice.querySelector('[data-flags-close]').addEventListener('click', function () {
      try { localStorage.setItem(key, '1'); } catch (e) {}
      notice.remove();
    });
  });
})();
</script>
HTML;
        }

        /**
         * Al terminar cada petición: informa al portal de lo nuevo que vio.
         * Cada flag o rol se informa una sola vez al día como máximo, y el uso de
         * cada flag una vez por hora.
         */
        public static function report(): void
        {
            if (! self::$canReport || ! self::active()) {
                return;
            }

            // Una vez por hora se recorren las páginas: así el portal conoce todos los
            // módulos nada más conectarse, sin esperar a que alguien visite cada página.
            $scan = self::cacheGet('scanned') === null;
            if ($scan) {
                self::rememberScannedModules();
            }

            // Los flags y roles de CONFIG se envían la primera vez y cada vez que cambian.
            $declaredChanged = (CONFIG['flags'] || CONFIG['roles']) && self::cacheGet(self::declaredKey()) === null;

            if (! self::$pending['flags'] && ! self::$pending['roles'] && ! self::$used && ! $declaredChanged) {
                if ($scan) {
                    self::cachePut('scanned', true, 3600);
                }

                return;
            }

            $result = self::sync();

            if ($result['ok']) {
                self::markReported();
                if ($scan) {
                    self::cachePut('scanned', true, 3600);
                }
            }

            self::$pending = ['flags' => [], 'roles' => []];
            self::$used = [];
        }

        /**
         * Módulos del sistema a partir de sus archivos .php (la carpeta de flags.php):
         *   ['modulo-producto' => ['key' => ..., 'name' => ..., 'description' => 'Páginas: ...', 'default' => true], ...]
         *
         * No son páginas los archivos que otros incluyen (conexion.php, cabeceras...) ni
         * las librerías: carpetas con archivos que se incluyen desde fuera de ellas
         * (includes/, fpdf/...), que se saltan enteras.
         */
        public static function scan(): array
        {
            if (self::byController()) {
                return self::scanControllers();
            }

            $root = __DIR__;
            $files = [];
            $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                function (\SplFileInfo $file) {
                    $name = $file->getFilename();

                    return $name[0] !== '.' && ! ($file->isDir() && in_array(strtolower($name), self::SKIP_DIRS, true));
                }
            ));
            foreach ($iterator as $file) {
                if (strtolower($file->getExtension()) === 'php' && $file->getRealPath() !== __FILE__) {
                    $files[] = $file->getRealPath();
                }
                if (count($files) >= 3000) {
                    break;
                }
            }

            // Qué archivos se incluyen y qué carpetas son librerías.
            $included = [];
            $libraries = [];
            foreach ($files as $file) {
                $code = (string) @file_get_contents($file);
                if (! preg_match_all('/\b(?:require|include)(?:_once)?\b([^;]*)/i', $code, $matches)) {
                    continue;
                }
                foreach ($matches[1] as $expression) {
                    if (! preg_match_all('/[\'"]([^\'"]+\.php)[\'"]/i', $expression, $paths)) {
                        continue;
                    }
                    $path = ltrim(end($paths[1]), '/');
                    $target = realpath(dirname($file).'/'.$path) ?: realpath($root.'/'.$path);
                    if ($target === false) {
                        continue;
                    }
                    $included[$target] = true;
                    // Se incluye desde fuera de su carpeta (y no desde una subcarpeta): librería.
                    if (strpos(dirname($file).'/', dirname($target).'/') !== 0) {
                        $libraries[dirname($target)] = true;
                    }
                }
            }

            $modules = [];
            foreach ($files as $file) {
                if (isset($included[$file]) || self::insideAny($file, array_keys($libraries))) {
                    continue;
                }
                // El módulo recoge también las páginas de sus submódulos.
                foreach (self::modulesFor($file) as $key => $module) {
                    $modules[$key] = ($modules[$key] ?? $module + ['pages' => []]);
                    $modules[$key]['pages'][] = substr($file, strlen($root) + 1);
                }
            }
            ksort($modules);

            // Primero los módulos: si hay que recortar, que no quede un submódulo sin su padre.
            uasort($modules, function (array $a, array $b) {
                return [$a['parent'] !== null, $a['key']] <=> [$b['parent'] !== null, $b['key']];
            });

            $modules = array_map(function (array $module) {
                sort($module['pages']);
                $module['description'] = substr('Páginas: '.implode(', ', $module['pages']), 0, 1000);
                unset($module['pages']);

                return $module;
            }, array_slice($modules, 0, 150, true));
            ksort($modules);

            return $modules;
        }

        /**
         * Envía al portal los flags y roles declarados y los descubiertos en esta petición.
         */
        public static function sync(): array
        {
            $flags = self::$pending['flags'];
            foreach (CONFIG['flags'] as $key => $flag) {
                $flags[$key] = [
                    'key' => $key,
                    'name' => $flag['name'] ?? null,
                    'description' => $flag['description'] ?? null,
                    'default' => (bool) ($flag['default'] ?? false),
                ];
            }

            $roles = self::$pending['roles'];
            foreach (CONFIG['roles'] as $value => $label) {
                $roles[$value] = ['value' => (string) $value, 'label' => $label];
            }

            $response = self::request('POST', 'api/sync', [
                'flags' => array_values($flags),
                'roles' => array_values($roles),
                'used' => array_map('strval', array_keys(self::$used)),
            ]);

            if ($response === null) {
                return ['ok' => false, 'message' => 'No se pudo conectar con '.CONFIG['url'].'.', 'status' => null];
            }
            if ($response['code'] < 200 || $response['code'] >= 300) {
                return ['ok' => false, 'message' => self::failure($response), 'status' => null];
            }

            return ['ok' => true, 'message' => 'Conectada con el portal.', 'status' => $response['json']['status'] ?? null];
        }

        /**
         * ¿Puede conectarse? Hace falta la dirección, el token y PHP 8.3 o superior.
         */
        public static function active(): bool
        {
            return PHP_VERSION_ID >= 80300 && self::configured();
        }

        public static function configured(): bool
        {
            foreach ([CONFIG['url'], CONFIG['token']] as $value) {
                if ($value === '' || strpos($value, '__FLAGS_') === 0) {
                    return false;
                }
            }

            return true;
        }

        /**
         * php flags.php: comprueba la conexión e informa los flags declarados.
         */
        public static function cli(): int
        {
            echo 'Portal:   '.CONFIG['url']."\n";
            echo 'Ambiente: '.CONFIG['environment']."\n";

            if (PHP_VERSION_ID < 80300) {
                echo 'PHP '.PHP_VERSION." es muy antiguo: hace falta PHP 8.3 o superior.\n";

                return 1;
            }
            if (! self::configured()) {
                echo "Faltan la dirección del portal o el token al principio de flags.php.\n";

                return 1;
            }

            $status = self::status();
            $modules = self::rememberScannedModules();
            $sync = null;
            if (self::$canReport) {
                $sync = self::sync();
                if ($sync['ok']) {
                    self::markReported();
                    self::cachePut('scanned', true, 3600);
                }
            }

            if ($status['ok']) {
                echo 'Conectada y aprobada. Flags recibidos: '.count($status['flags'])."\n";
                foreach ($status['flags'] as $key => $value) {
                    echo '  '.($value ? '[on]  ' : '[off] ').$key."\n";
                }
            } elseif ($status['status'] === 'pending') {
                echo "Conectada, pero pendiente de aprobación: un Admin tiene que aprobarla en el portal.\n";
            } else {
                echo $status['error']."\n";

                return 1;
            }

            if ($sync !== null && ! $sync['ok']) {
                echo $sync['message']."\n";
            }
            echo "\n".(self::byController() ? 'Módulos encontrados en los controllers' : 'Módulos encontrados en las páginas').': '.count($modules)."\n";
            foreach ($modules as $key => $module) {
                echo "  {$key}  ({$module['description']})\n";
            }
            if (CONFIG['flags']) {
                echo 'Declarados en CONFIG: '.count(CONFIG['flags'])." flags o módulos.\n";
            }
            if ($sync !== null && $sync['ok']) {
                echo "Todo informado al portal.\n";
            }

            return 0;
        }

        private static function fetch(string $user, ?string $role, ?string $email = null, ?string $name = null): array
        {
            $result = ['ok' => false, 'error' => null, 'status' => null, 'user' => $user, 'role' => $role, 'flags' => [], 'notices' => []];

            if (! self::active()) {
                return array_merge($result, ['error' => 'Sin conexión: falta el token o PHP es anterior a 8.3.']);
            }

            if ($role !== null) {
                self::remember('roles', $role, ['value' => $role]);
            }

            $cached = self::cacheGet(self::cacheKey($user, $role));
            if (is_array($cached)) {
                return array_merge($result, ['ok' => true, 'status' => 'approved'], $cached);
            }

            // http_build_query no incluye los null (rol o email que no hay).
            $response = self::request('GET', 'api/flags/'.rawurlencode(CONFIG['environment']).'?'.http_build_query([
                'user' => $user,
                'role' => $role,
                'email' => $email,
                'name' => $name,
            ]));

            if ($response === null) {
                self::$canReport = false; // no sumar otra espera a cada petición

                return array_merge($result, ['error' => 'No se pudo conectar con '.CONFIG['url'].'.']);
            }

            // 403 = pendiente de aprobación: el portal sí acepta que le informe sus flags.
            self::$canReport = in_array($response['code'], [200, 403], true);

            if ($response['code'] !== 200) {
                return array_merge($result, ['error' => self::failure($response), 'status' => $response['json']['status'] ?? null]);
            }

            $data = [
                'flags' => array_map('boolval', (array) ($response['json']['flags'] ?? [])),
                // Portales anteriores a los avisos no lo mandan.
                'notices' => array_filter((array) ($response['json']['notices'] ?? []), 'is_array'),
            ];
            self::cachePut(self::cacheKey($user, $role), $data, (int) CONFIG['cache_ttl']);

            return array_merge($result, ['ok' => true, 'status' => 'approved'], $data);
        }

        /**
         * Petición al portal. null si no se pudo conectar.
         *
         * @return array{code: int, json: array|null}|null
         */
        private static function request(string $method, string $path, ?array $body = null): ?array
        {
            $url = rtrim(CONFIG['url'], '/').'/'.$path;
            $headers = ['Authorization: Bearer '.CONFIG['token'], 'Accept: application/json'];
            $payload = $body === null ? null : json_encode($body);
            if ($payload !== null) {
                $headers[] = 'Content-Type: application/json';
            }

            if (function_exists('curl_init')) {
                $curl = curl_init($url);
                curl_setopt_array($curl, [
                    CURLOPT_CUSTOMREQUEST => $method,
                    CURLOPT_HTTPHEADER => $headers,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => (int) CONFIG['timeout'],
                    CURLOPT_CONNECTTIMEOUT => (int) CONFIG['timeout'],
                ]);
                if ($payload !== null) {
                    curl_setopt($curl, CURLOPT_POSTFIELDS, $payload);
                }
                $content = curl_exec($curl);
                $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            } else {
                $content = @file_get_contents($url, false, stream_context_create(['http' => [
                    'method' => $method,
                    'header' => implode("\r\n", $headers),
                    'content' => (string) $payload,
                    'timeout' => (int) CONFIG['timeout'],
                    'ignore_errors' => true,
                ]]));
                $code = isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', $http_response_header[0].' ', $m) ? (int) $m[1] : 0;
            }

            if ($content === false || $code === 0) {
                error_log('Portal de flags inalcanzable: '.$url);

                return null;
            }

            $json = json_decode((string) $content, true);

            return ['code' => $code, 'json' => is_array($json) ? $json : null];
        }

        private static function failure(array $response): string
        {
            return "El portal respondió {$response['code']}: ".($response['json']['message'] ?? 'error desconocido');
        }

        private static function byController(): bool
        {
            return (CONFIG['by'] ?? 'pages') === 'controller' && CONFIG['modules'];
        }

        /**
         * Módulos de los controllers: uno por controller y un submódulo por cada función.
         *
         * @return array<string, array{key: string, name: string, description: string, default: bool, parent: string|null}>
         */
        private static function scanControllers(): array
        {
            $modules = [];
            foreach (self::controllers(true) as $controller) {
                $functions = array_values($controller['methods']);
                $first = self::controllerModules($controller, null);
                $key = array_key_first($first);
                $modules[$key] = $first[$key] + ['description' => substr(
                    'Controller '.$controller['class'].' ('.$controller['file'].'). Funciones: '.implode(', ', $functions), 0, 1000)];
                foreach ($functions as $method) {
                    $sub = self::controllerModules($controller, $method);
                    $subKey = array_key_last($sub);
                    $modules[$subKey] = $sub[$subKey] + ['description' => substr(
                        "Función {$controller['class']}::{$method} ({$controller['file']})", 0, 1000)];
                }
            }

            // Primero los controllers: si hay que recortar, que no quede una función sin su controller.
            uasort($modules, function (array $a, array $b) {
                return [$a['parent'] !== null, $a['key']] <=> [$b['parent'] !== null, $b['key']];
            });
            $modules = array_slice($modules, 0, 190, true);
            ksort($modules);

            return $modules;
        }

        /**
         * Módulo del controller y, si se da, submódulo de la función, primero el padre.
         *
         * @return array<string, array{key: string, name: string, default: bool, parent: string|null}>
         */
        private static function controllerModules(array $controller, ?string $method): array
        {
            $key = substr(self::PREFIX.implode('-', $controller['words']), 0, 100);
            $modules = [$key => [
                'key' => $key,
                'name' => 'Módulo '.$controller['label'],
                'default' => true,
                'parent' => null,
            ]];

            if ($method !== null && (CONFIG['submodules'] ?? true)) {
                $words = self::nameWords($method);
                $subKey = substr($key.'-'.implode('-', $words), 0, 100);
                $label = self::METHOD_LABELS[strtolower($method)] ?? ucfirst(implode(' ', $words));
                $modules[$subKey] = [
                    'key' => $subKey,
                    'name' => 'Submódulo '.$controller['label'].' › '.$label,
                    'default' => true,
                    'parent' => $key,
                ];
            }

            return $modules;
        }

        /**
         * Controller y función que atiende esta visita, según la URL. [null, null] si no
         * es de ningún controller (entonces la página no se bloquea).
         *
         * @return array{0: array|null, 1: string|null}
         */
        private static function requestedController(string $script): array
        {
            $params = array_merge($_POST, $_GET);
            $pick = function ($config, array $defaults) use ($params): ?string {
                foreach ($config !== null ? [$config] : $defaults as $name) {
                    if (isset($params[$name]) && is_scalar($params[$name]) && (string) $params[$name] !== '') {
                        return (string) $params[$name];
                    }
                }

                return null;
            };
            $action = $pick(CONFIG['action_param'] ?? null, self::ACTION_PARAMS);

            // 1. index.php?controller=ventas&action=anular
            $name = $pick(CONFIG['controller_param'] ?? null, self::CONTROLLER_PARAMS);
            if ($name !== null && ($controller = self::findController($name)) !== null) {
                return [$controller, self::findMethod($controller, $action)];
            }

            // 2. Se entró directo al archivo del controller: controllers/VentasController.php?action=anular
            $real = realpath($script) ?: $script;
            foreach (self::controllers() as $controller) {
                if (__DIR__.'/'.$controller['file'] === $real) {
                    return [$controller, self::findMethod($controller, $action)];
                }
            }

            // 3. URL amigable: /ventas/anular o index.php/ventas/anular
            $path = (string) ($_SERVER['PATH_INFO'] ?? '');
            if ($path === '') {
                $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
                $base = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
                if ($base !== '' && strpos($path, $base.'/') === 0) {
                    $path = substr($path, strlen($base));
                }
            }
            $segments = array_values(array_filter(explode('/', urldecode($path)), function ($segment) {
                return $segment !== '' && ! preg_match('/\.php$/i', $segment);
            }));
            if ($segments && ($controller = self::findController($segments[0])) !== null) {
                return [$controller, self::findMethod($controller, $action ?? ($segments[1] ?? null))];
            }

            return [null, null];
        }

        /** El controller por su nombre: "ventas", "Ventas", "VentasController", "ventas_controller"... */
        private static function findController(string $name): ?array
        {
            $wanted = self::compact($name);
            foreach (self::controllers() as $controller) {
                if (in_array($wanted, $controller['aliases'], true)) {
                    return $controller;
                }
            }

            return null;
        }

        /** La función pedida, o "index" si no se pidió ninguna y existe; null si no es del controller. */
        private static function findMethod(array $controller, ?string $method): ?string
        {
            $wanted = self::compact($method ?? 'index');
            foreach ($controller['methods'] as $name) {
                if (self::compact($name) === $wanted) {
                    return $name;
                }
            }

            return null;
        }

        /** "Ver-Detalle", "ver_detalle", "verDetalle" -> "verdetalle" */
        private static function compact(string $name): string
        {
            return preg_replace('/[^a-z0-9]/', '', strtolower($name));
        }

        /** "VentasController" -> ['ventas'], "verDetalle" -> ['ver', 'detalle'] */
        private static function nameWords(string $name): array
        {
            return self::words(preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', ' ', $name));
        }

        /**
         * Controllers del sistema (se guardan una hora): sus clases y funciones públicas.
         *
         * @return list<array{class: string, file: string, words: list<string>, label: string, aliases: list<string>, methods: list<string>}>
         */
        private static function controllers(bool $fresh = false): array
        {
            static $controllers = null;
            if ($controllers !== null && ! $fresh) {
                return $controllers;
            }
            $cached = $fresh ? null : self::cacheGet('controllers:v1');
            if (is_array($cached)) {
                return $controllers = $cached;
            }

            $root = __DIR__;
            $ignored = array_map('strtolower', array_merge(self::ALWAYS_IGNORED, ['auth'], CONFIG['ignore']));
            $found = [];
            $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                function (\SplFileInfo $file) {
                    $name = $file->getFilename();

                    return $name[0] !== '.' && ! ($file->isDir() && in_array(strtolower($name), self::SKIP_DIRS, true));
                }
            ));
            $files = 0;
            foreach ($iterator as $file) {
                if (strtolower($file->getExtension()) !== 'php' || $file->getRealPath() === __FILE__ || ++$files > 5000) {
                    continue;
                }
                $relative = str_replace('\\', '/', substr($file->getRealPath(), strlen($root) + 1));
                $inDir = (bool) array_intersect(array_map('strtolower', explode('/', dirname($relative))), self::CONTROLLER_DIRS);
                $named = (bool) preg_match('/(controller|controlador)$/i', $file->getBasename('.php'));
                if (! $inDir && ! $named) {
                    continue;
                }

                foreach (self::classesIn($file->getRealPath()) as $class => $info) {
                    $base = preg_replace('/^(controller|controlador)_?|_?(controller|controlador)$/i', '', $class);
                    if ($info['abstract'] || $base === '' || strtolower($base) === 'base'
                        || (! $inDir && ! preg_match('/(controller|controlador)/i', $class))) {
                        continue; // la clase base de la que heredan los demás
                    }
                    $words = self::nameWords($base);
                    if (! $words || in_array($words[0], $ignored, true) || in_array(implode('-', $words), $ignored, true)) {
                        continue;
                    }
                    $key = implode('-', $words);
                    $found[$key] = [
                        'class' => $class,
                        'file' => $relative,
                        'words' => $words,
                        'label' => ucfirst(implode(' ', $words)),
                        'aliases' => array_values(array_unique([self::compact($class), self::compact($base)])),
                        'methods' => array_values(array_unique(array_merge($found[$key]['methods'] ?? [], $info['methods']))),
                    ];
                }
            }
            ksort($found);
            $controllers = array_values($found);
            self::cachePut('controllers:v1', $controllers, 3600);

            return $controllers;
        }

        /**
         * Clases de un archivo con sus funciones públicas (sin las mágicas __construct...).
         * Se lee el código sin ejecutarlo.
         *
         * @return array<string, array{abstract: bool, methods: list<string>}>
         */
        private static function classesIn(string $file): array
        {
            $tokens = @token_get_all((string) @file_get_contents($file));
            $skip = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
            $modifiers = [T_ABSTRACT, T_FINAL, T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_READONLY];
            $next = function (int $i) use ($tokens, $skip) {
                for ($j = $i + 1; isset($tokens[$j]); $j++) {
                    if (is_array($tokens[$j]) && in_array($tokens[$j][0], $skip, true) || $tokens[$j] === '&') {
                        continue;
                    }

                    return is_array($tokens[$j]) && $tokens[$j][0] === T_STRING ? $tokens[$j][1] : null;
                }

                return null;
            };
            $previous = function (int $i) use ($tokens, $skip) {
                for ($j = $i - 1; $j >= 0; $j--) {
                    if (! (is_array($tokens[$j]) && in_array($tokens[$j][0], $skip, true))) {
                        return is_array($tokens[$j]) ? $tokens[$j][0] : $tokens[$j];
                    }
                }

                return null;
            };

            $classes = [];
            $class = null;
            $classDepth = 0;
            $depth = 0;
            $seen = [];
            foreach ($tokens as $i => $token) {
                if (is_string($token)) {
                    if ($token === '{') {
                        $depth++;
                    } elseif ($token === '}') {
                        $depth--;
                        if ($class !== null && $depth === $classDepth) {
                            $class = null;
                        }
                    }
                    if ($token !== '&') {
                        $seen = [];
                    }

                    continue;
                }
                [$id, $text] = $token;
                if ($id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                    $depth++;
                } elseif (in_array($id, $modifiers, true)) {
                    $seen[] = $id;
                } elseif ($id === T_CLASS && $class === null && ! in_array($previous($i), [T_DOUBLE_COLON, T_NEW], true)) {
                    $name = $next($i);
                    if ($name !== null) {
                        $class = $name;
                        $classDepth = $depth;
                        $classes[$name] = ['abstract' => in_array(T_ABSTRACT, $seen, true), 'methods' => []];
                    }
                    $seen = [];
                } elseif ($id === T_FUNCTION && $class !== null && $depth === $classDepth + 1) {
                    $name = $next($i);
                    if ($name !== null && strpos($name, '__') !== 0
                        && ! in_array(T_PRIVATE, $seen, true) && ! in_array(T_PROTECTED, $seen, true)) {
                        $classes[$class]['methods'][] = $name;
                    }
                    $seen = [];
                } elseif (! in_array($id, $skip, true)) {
                    $seen = [];
                }
            }

            return $classes;
        }

        /**
         * Palabras del módulo y, si lo hay, del submódulo de una página:
         *   "eliminar_producto.php"        -> [['producto']]
         *   "inventario/kardex.php"        -> [['inventario'], ['kardex']]
         *   "ventas/reportes/mensual.php"  -> [['venta'], ['reporte']]  (dos niveles como máximo)
         *   "ventas/index.php", "ventas/listar.php" -> [['venta']]
         * Las carpetas que solo agrupan (src, modulos... ver GROUP_DIRS) no cuentan.
         *
         * @return list<list<string>>
         */
        private static function moduleWords(string $script): array
        {
            if (! CONFIG['modules'] || $script === '') {
                return [];
            }

            $name = strtolower(pathinfo($script, PATHINFO_FILENAME));
            $ignored = array_map('strtolower', array_merge(self::ALWAYS_IGNORED, CONFIG['ignore']));
            // index.php dentro de una carpeta es la portada de ese módulo; en la raíz no es nada.
            $isIgnored = in_array($name, $ignored, true) || in_array(str_replace('_', '-', $name), $ignored, true);

            // Carpetas desde la raíz del sistema (donde está este archivo).
            $real = realpath($script) ?: $script;
            $relative = strpos($real, __DIR__.'/') === 0 ? substr($real, strlen(__DIR__) + 1) : basename($real);
            $groups = array_map('strtolower', array_merge(self::GROUP_DIRS, CONFIG['group_dirs'] ?? []));
            $dirs = [];
            foreach (array_slice(explode('/', $relative), 0, -1) as $dir) {
                $words = self::words($dir);
                if ($words && ! in_array(strtolower($dir), $groups, true)) {
                    $dirs[] = $words;
                }
            }

            if ($isIgnored && ($name !== 'index' || ! $dirs)) {
                return [];
            }

            if (isset(CONFIG['map'][$name])) {
                $page = self::words((string) CONFIG['map'][$name]);
            } else {
                $page = $isIgnored ? [] : self::words($name);
                // Acciones al principio o al final: eliminar_producto, producto_editar -> producto.
                while ($page && in_array($page[0], self::ACTIONS, true)) {
                    array_shift($page);
                }
                while ($page && in_array(end($page), self::ACTIONS, true)) {
                    array_pop($page);
                }
            }

            // "pdf/generar.php": solo una acción, el módulo es la carpeta.
            if (! $dirs) {
                return $page ? [self::singularWords($page)] : [];
            }

            $levels = [self::singularWords($dirs[0])];
            if (CONFIG['submodules'] ?? true) {
                $sub = isset($dirs[1]) ? $dirs[1] : $page;
                if ($sub && self::singularWords($sub) !== $levels[0]) {
                    $levels[] = self::singularWords($sub);
                }
            }

            return $levels;
        }

        /** ['lista', 'productos'] -> ['lista', 'producto']: solo la última palabra. */
        private static function singularWords(array $words): array
        {
            $words[] = self::singular(array_pop($words));

            return $words;
        }

        private static function words(string $text): array
        {
            return preg_split('/[^a-z0-9]+/', strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        /** productos -> producto, proveedores -> proveedor, roles -> rol. */
        private static function singular(string $word): string
        {
            if (strlen($word) <= 3 || substr($word, -1) !== 's') {
                return $word;
            }
            if (substr($word, -2) === 'es' && in_array(substr($word, -3, 1), ['l', 'r', 'n', 'd', 'j', 'y'], true)) {
                return substr($word, 0, -2);
            }

            return substr($word, 0, -1);
        }

        /**
         * Datos de la sesión sin interferir con la del sistema: si aún no la abrió,
         * se lee y se cierra enseguida para que su propio session_start() funcione igual.
         */
        private static function session(): array
        {
            if (session_status() === PHP_SESSION_ACTIVE) {
                return (array) $_SESSION;
            }
            if (PHP_SAPI === 'cli' || session_status() === PHP_SESSION_DISABLED
                || headers_sent() || ! isset($_COOKIE[session_name()])) {
                return [];
            }

            @session_start(['read_and_close' => true]);

            return isset($_SESSION) ? (array) $_SESSION : [];
        }

        private static function userId(array $session): string
        {
            $keys = CONFIG['user'] !== null
                ? [CONFIG['user']]
                : ['idUser', 'id_usuario', 'user_id', 'usuario_id', 'id', 'usuario', 'user'];

            foreach ($keys as $key) {
                if (isset($session[$key]) && is_scalar($session[$key]) && $session[$key] !== '') {
                    return substr((string) $session[$key], 0, 100);
                }
            }

            // Sin sesión: todos los visitantes cuentan como el mismo usuario.
            return 'guest';
        }

        /**
         * Email del usuario, para las listas de usuarios concretos del portal, o null.
         */
        private static function userEmail(array $session): ?string
        {
            if (CONFIG['email'] === false) {
                return null;
            }

            $keys = CONFIG['email'] !== null ? [CONFIG['email']] : ['email', 'correo', 'mail', 'user_email', 'usuario_email'];

            foreach ($keys as $key) {
                if (isset($session[$key]) && is_string($session[$key]) && str_contains($session[$key], '@')) {
                    return substr($session[$key], 0, 255);
                }
            }

            return null;
        }

        /**
         * Nombre del usuario, para el buscador de usuarios concretos del portal, o null.
         */
        private static function userName(array $session): ?string
        {
            if (CONFIG['name'] === false) {
                return null;
            }

            $keys = CONFIG['name'] !== null
                ? [CONFIG['name']]
                : ['nombre', 'name', 'nombre_usuario', 'usuario_nombre', 'nombre_completo', 'user_name'];

            foreach ($keys as $key) {
                if (isset($session[$key]) && is_string($session[$key]) && trim($session[$key]) !== '') {
                    // mb_substr si está: cortar bytes podría partir una letra con tilde.
                    $name = trim($session[$key]);

                    return function_exists('mb_substr') ? mb_substr($name, 0, 150) : substr($name, 0, 150);
                }
            }

            return null;
        }

        private static function role(array $session): ?string
        {
            if (CONFIG['role'] === false) {
                return null;
            }

            $keys = CONFIG['role'] !== null ? [CONFIG['role']] : self::ROLE_KEYS;

            foreach ($keys as $key) {
                $role = $session[$key] ?? null;
                // ['id' => 1, 'nombre' => 'Admin'] -> "Admin".
                if (is_array($role)) {
                    $role = $role['nombre'] ?? $role['name'] ?? $role['rol'] ?? $role['id'] ?? null;
                }
                if (is_scalar($role) && $role !== '' && ! is_bool($role)) {
                    return substr((string) $role, 0, 50);
                }
            }

            return null;
        }

        /**
         * Anota un flag o rol para informarlo al portal, si no se informó hace poco.
         */
        private static function remember(string $type, string $key, array $data): void
        {
            if (! isset(self::$pending[$type][$key]) && self::cacheGet(self::reportedKey($type, $key)) === null) {
                self::$pending[$type][$key] = $data;
            }
        }

        /**
         * Los módulos de scan() se envían siempre (una vez por hora): traen la lista
         * completa de páginas, que la visita a una sola página no conoce.
         */
        private static function rememberScannedModules(): array
        {
            $modules = self::scan();
            foreach ($modules as $key => $module) {
                self::$pending['flags'][$key] = $module;
            }

            return $modules;
        }

        private static function markReported(): void
        {
            foreach (self::$pending as $type => $items) {
                foreach (array_keys($items) as $key) {
                    self::cachePut(self::reportedKey($type, (string) $key), true, 86400);
                }
            }
            foreach (array_keys(self::$used) as $key) {
                self::cachePut(self::usedKey((string) $key), true, 3600);
            }
            self::cachePut(self::declaredKey(), true, 365 * 86400);
        }

        private static function insideAny(string $file, array $dirs): bool
        {
            foreach ($dirs as $dir) {
                if (strpos($file, $dir.'/') === 0) {
                    return true;
                }
            }

            return false;
        }

        private static function declaredKey(): string
        {
            return 'declared:'.md5(json_encode([CONFIG['flags'], CONFIG['roles']]));
        }

        private static function reportedKey(string $type, string $key): string
        {
            return "reported:{$type}:{$key}";
        }

        private static function usedKey(string $key): string
        {
            return "used:{$key}";
        }

        private static function cacheKey(string $user, ?string $role): string
        {
            // v2: guarda flags y avisos (antes solo flags).
            return 'flags:v2:'.CONFIG['environment'].":{$user}:{$role}";
        }

        /*
         * Caché en archivos, en la carpeta temporal del sistema. Cambia si cambia el
         * portal o el token: la caché anterior deja de usarse.
         */

        private static function cacheFile(string $key): string
        {
            $dir = sys_get_temp_dir().'/flags-portal-'.md5(CONFIG['url'].'|'.CONFIG['token']);
            if (! is_dir($dir)) {
                @mkdir($dir, 0700, true);
            }

            return $dir.'/'.md5($key).'.json';
        }

        private static function cacheGet(string $key)
        {
            $content = @file_get_contents(self::cacheFile($key));
            $data = $content === false ? null : json_decode($content, true);

            return is_array($data) && ($data['expires'] ?? 0) > time() ? $data['value'] : null;
        }

        private static function cachePut(string $key, $value, int $seconds): void
        {
            $file = self::cacheFile($key);
            $tmp = $file.'.'.uniqid('', true);

            if (@file_put_contents($tmp, json_encode(['expires' => time() + $seconds, 'value' => $value])) !== false) {
                @rename($tmp, $file);
            }
        }
    }
}

namespace {

    if (! class_exists('Flags', false)) {
        class_alias(\FlagsPortal\Flags::class, 'Flags');
    }

    if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
        exit(\FlagsPortal\Flags::cli());
    }

    \FlagsPortal\Flags::guard();
}
