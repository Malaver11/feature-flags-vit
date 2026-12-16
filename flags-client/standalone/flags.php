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
 * Requiere PHP 7.1 o superior. En un PHP más antiguo no se conecta: todo usa sus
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
        // encender un flag solo para ciertos roles. null = se busca sola: rol, role, perfil,
        // id_rol, rol_id, idRol, id_perfil, perfil_id, cargo, tipo_usuario, nivel..., también
        // dentro de los datos del usuario ($_SESSION['usuario']['rol']), la clave que use el
        // código del sistema y, si solo hay un sí/no (is_admin, es_admin), los roles "admin"
        // y "usuario". Dentro de otra clave: 'usuario.rol'. false = no se envían roles.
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
        //                   función atiende cada visita no hace falta configurar nada:
        //                   - un valor de la petición que es el nombre de un controller y otro que
        //                     es una de sus funciones, en cualquier parámetro o en la URL:
        //                     ?controller=ventas&action=anular, ?m=ventas&op=anular, /ventas/anular
        //                   - entrar directo al archivo: controllers/VentasController.php?a=anular
        //                   - si el sistema carga sus clases con autoload, el controller que pide
        //                   - y lo aprendido: al terminar cada visita se mira qué controller se
        //                     cargó de verdad. Así ?p=fact -> FacturaController se aprende solo
        //                     (solo la primera visita de cada forma nueva pasa sin comprobar).
        //                   Para no depender de nada de eso, en el router del sistema:
        //                     Flags::controller('Ventas', 'anular');
        //   'carpeta'    -> como 'controller', pero agrupado por la carpeta del controller:
        //                   la carpeta es el módulo, cada controller un submódulo y cada función
        //                   su propio flag dentro del controller:
        //                     ventas/FacturaController.php::anular -> "modulo-ventas" ›
        //                     "modulo-ventas-factura" › "modulo-ventas-factura-anular"
        //                   Si el controller se llama como su carpeta (ventas/VentasController.php),
        //                   sus funciones van directo dentro de la carpeta. Los controllers que no
        //                   están en una carpeta propia (controllers/ClientesController.php) son
        //                   un módulo, como en 'controller'.
        //                   Con 'controller' y 'carpeta', create + store son un solo flag ("alta")
        //                   y edit + update otro ("edicion"). Es la misma regla que en Laravel.
        'by' => 'pages',

        // El MENÚ del sistema manda sobre 'by': se lee de sus archivos (sin ejecutarlos) y cada
        // opción agrupa lo que abre, con los nombres que ve el usuario:
        //   sección "VENTAS" › opción "Facturas" (facturas.php o ?c=factura)  ->  "modulo-ventas" ›
        //   "modulo-ventas-facturas" (y con controllers, sus funciones debajo)
        // Con páginas, las del mismo módulo van con la opción: eliminar_factura.php con facturas.php.
        // Lo que no está en el menú sigue la regla de 'by'. Un menú que se arma con datos de la
        // base de datos no se puede leer así: entonces solo cuenta 'by'. false = no leer el menú.
        'menu' => true,

        // Nunca quedan submódulos invertidos ("Reportes › Ventas" y "Ventas › Reportes"): cada par de
        // nombres tiene un solo orden. Manda el menú; si no lo ordena, la mayoría de las páginas o
        // carpetas; si empatan, arriba el nombre que agrupa más cosas, y si no, el alfabético.
        // false = cada página como la deja su fuente (php flags.php avisa de las inversiones).
        'majority' => true,

        // Solo con 'controller' o 'carpeta', y casi nunca hace falta: nombre del parámetro de la
        // URL con el controller y con la función, si se quiere que SOLO se mire ese.
        // null = se averigua solo (ver 'by').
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
        public const SKIP_DIRS = [
            'vendor', 'node_modules', 'storage', 'cache', 'tmp', 'temp', 'logs', 'log', 'tests', 'test',
            'migrations', 'lang', 'locale',
        ];

        /**
         * Controllers que traen Laravel o sus kits (Breeze, Jetstream, laravel/ui) para iniciar
         * sesión, registrarse y cambiar la contraseña: nunca son módulos, ni los de una
         * carpeta auth/. Los mismos que en el paquete de Laravel (RouteModules).
         */
        public const FRAMEWORK_CONTROLLERS = [
            'AuthenticatedSessionController', 'RegisteredUserController', 'PasswordResetLinkController',
            'NewPasswordController', 'PasswordController', 'ConfirmablePasswordController',
            'EmailVerificationPromptController', 'EmailVerificationNotificationController', 'VerifyEmailController',
            'LoginController', 'RegisterController', 'ForgotPasswordController', 'ResetPasswordController',
            'ConfirmPasswordController', 'VerificationController', 'LogoutController',
            'TwoFactorAuthenticatedSessionController', 'TwoFactorAuthenticationController', 'PasskeyController',
            'CsrfCookieController', 'RedirectController', 'ViewController',
        ];

        /** Claves de $_SESSION que guardan los datos del usuario: $_SESSION['usuario']['rol']. */
        public const USER_CONTAINERS = [
            'usuario', 'user', 'auth', 'login', 'logged', 'logueado', 'usuario_logueado', 'current_user',
            'datos_usuario', 'user_data', 'userdata', 'sesion', 'session', 'datos', 'data', 'cuenta',
        ];

        /** Carpetas que solo agrupan páginas: no son un módulo (ver CONFIG['group_dirs']). */
        public const GROUP_DIRS = [
            'src', 'app', 'public', 'pages', 'paginas', 'vistas', 'views', 'modulos', 'modules',
            'admin', 'panel', 'sistema',
        ];

        /** Claves de $_SESSION donde se busca el rol si CONFIG['role'] es null. */
        public const ROLE_KEYS = [
            'rol_nombre', 'nombre_rol', 'perfil_nombre', 'nombre_perfil', 'rol', 'role', 'perfil', 'roles',
            'tipo_usuario', 'tipoUsuario', 'user_type', 'usertype', 'cargo', 'nivel', 'nivel_acceso',
            'privilegio', 'tipo', 'id_rol', 'rol_id', 'role_id', 'idRol', 'idrol', 'id_perfil', 'perfil_id',
            'idPerfil', 'idperfil', 'id_tipo_usuario', 'tipo_usuario_id', 'cargo_id', 'id_cargo',
        ];

        /** Claves sí/no de $_SESSION que dicen si el usuario es administrador. */
        public const ADMIN_KEYS = [
            'is_admin', 'isAdmin', 'es_admin', 'esAdmin', 'admin', 'administrador', 'es_administrador',
            'esAdministrador', 'is_superadmin', 'super_admin', 'superadmin', 'superusuario', 'es_superusuario',
        ];

        /** Claves de $_SESSION que suelen guardar los datos del usuario (con su rol dentro). */
        public const USER_SESSION_KEYS = [
            'usuario', 'user', 'auth', 'login', 'sesion', 'session', 'datos_usuario', 'datosUsuario', 'userdata',
            'user_data', 'usuario_actual', 'current_user', 'logged_user', 'empleado', 'cuenta',
        ];

        /** Primeras palabras que indican una acción sobre el módulo: eliminar_producto -> producto. */
        public const ACTIONS = [
            'lista', 'listar', 'listado', 'ver', 'nuevo', 'nueva', 'crear', 'agregar', 'registrar',
            'editar', 'modificar', 'actualizar', 'guardar', 'eliminar', 'borrar', 'gestionar',
            'buscar', 'generar', 'detalle', 'reporte', 'exportar', 'importar', 'imprimir', 'descargar',
            'consultar', 'procesar', 'ajax', 'anular', 'cancelar', 'aprobar', 'rechazar', 'confirmar',
            'activar', 'desactivar', 'mostrar', 'cambiar', 'enviar', 'asignar', 'duplicar', 'restaurar',
        ];

        /** Para las keys de los títulos del menú: "Facturación" -> "facturacion" (como Str::slug de Laravel). */
        public const ACCENTS = [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
            'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ü' => 'u', 'Ñ' => 'n',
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
            'destroy' => 'Eliminar', 'delete' => 'Eliminar', 'alta' => 'Alta (formulario y guardar)',
            'edicion' => 'Edición (formulario y guardar)',
        ];

        /** Funciones que van en pareja: un solo flag para el formulario y para guardar. */
        public const METHOD_GROUPS = ['create' => 'alta', 'store' => 'alta', 'edit' => 'edicion', 'update' => 'edicion'];

        /** Respuestas ya pedidas en esta petición, por usuario y rol. */
        private static $results = [];

        /** Flags y roles que el portal no conoce, para informarle al terminar. */
        private static $pending = ['flags' => [], 'roles' => []];

        /** De dónde sale cada módulo (menú, página, carpeta, controller, función): key => [fuente => true]. */
        private static $origins = [];

        /** Votos de cada par de nombres y cómo los escribe el menú (ver directions()). */
        private static $order = null;

        /** Flags consultados en esta petición que no se informaron en la última hora. */
        private static $used = [];

        /** false si en esta petición el portal no respondió o rechazó el token. */
        private static $canReport = true;

        /** Módulo y submódulo de la página actual, por key: ['modulo-venta' => ['key' => ..., 'name' => ..., ...]] */
        private static $modules = [];

        private static $guarded = false;

        /** Controller que atiende esta visita (su clase), si se supo al empezar o al cargarse. */
        private static $controller = null;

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
         * @return list<array{key: string, name: string, off_from: int, back_at: int|null}> horas en timestamp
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

            return $modules ? key(array_slice($modules, -1, 1, true)) : null;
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

            // Página del menú, o del mismo módulo que una página del menú: donde dice el menú.
            if ($levels) {
                $menu = self::menu();
                $real = realpath($script) ?: $script;
                $page = strpos($real, __DIR__.'/') === 0 ? substr($real, strlen(__DIR__) + 1) : null;
                $labels = ($page !== null ? ($menu['pages'][$page] ?? null) : null)
                    ?? ($menu['modules'][self::PREFIX.implode('-', array_merge(...$levels))] ?? null);
                if ($labels !== null) {
                    return self::buildLevels(self::labelLevels($labels));
                }
            }

            $real = realpath($script) ?: $script;
            $page = strpos($real, __DIR__.'/') === 0 ? substr($real, strlen(__DIR__) + 1) : basename($real);

            return self::buildLevels(array_map(function ($words) use ($page) {
                return ['words' => $words, 'label' => implode(' ', $words), 'source' => 'página '.$page];
            }, $levels));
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
                self::$controller = $controller['class'] ?? null;
                // Si no se supo por la URL, se sabrá cuando el sistema cargue la clase del controller.
                if ($controller === null) {
                    spl_autoload_register([self::class, 'autoloaded'], true, true);
                }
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
         * Solo hace algo con CONFIG['by'] = 'controller' o 'carpeta'.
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
            self::$controller = $found['class'];
            self::block((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
        }

        /**
         * Cargador de clases que no carga nada: solo se entera de que el sistema pide la
         * clase de un controller (con su propio autoload) cuando por la URL no se supo cuál
         * era. Así se sabe con exactitud, venga de donde venga el nombre.
         *
         * @internal
         */
        public static function autoloaded(string $class): void
        {
            if (self::$controller !== null) {
                return;
            }
            $short = substr($class, (int) strrpos('\\'.$class, '\\'));
            foreach (self::controllers() as $controller) {
                if ($controller['class'] === $short) {
                    self::$controller = $short;
                    self::$modules = self::controllerModules($controller, self::methodFromRequest($controller, self::requestValues(), null));
                    self::block((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));

                    return;
                }
            }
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
            if (self::byController()) {
                self::learn();
            }

            if (! self::$canReport || ! self::active()) {
                return;
            }

            // Una vez por hora se recorren las páginas: así el portal conoce todos los
            // módulos nada más conectarse, sin esperar a que alguien visite cada página.
            $scan = self::cacheGet('scanned') === null;
            if ($scan) {
                self::rememberScannedModules();
            }

            // Una vez al día, los roles del sistema (código y base de datos): así el portal
            // los tiene todos aunque todavía no haya entrado nadie con cada uno.
            if (CONFIG['role'] !== false && self::cacheGet('roles-scanned') === null && ! self::rememberDiscoveredRoles()) {
                self::cachePut('roles-scanned', true, 86400);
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
                self::cachePut('roles-scanned', true, 86400);
            }

            self::$pending = ['flags' => [], 'roles' => []];
            self::$used = [];
        }

        /**
         * Busca los roles del sistema y los deja para enviar: los del código (comparaciones
         * con el rol, volcados .sql) y la tabla de roles de su base de datos, leída con la
         * conexión que el propio sistema abrió (solo un SELECT). También recuerda la clave
         * de $_SESSION con el rol si el código usa una poco habitual. false si no encontró nada.
         */
        private static function rememberDiscoveredRoles(): bool
        {
            try {
                $found = self::findRolesInCode();
            } catch (\Throwable $e) {
                $found = ['key' => null, 'roles' => [], 'session' => []];
            }
            if (CONFIG['role'] === null && $found['key'] !== null && ! in_array($found['key'], self::ROLE_KEYS, true)) {
                self::cachePut('role-key', $found['key'], 30 * 86400);
            }

            // ¿La sesión guarda el número del rol (id_perfil = 2) o su nombre?
            $current = self::role(self::session());
            $byId = $current !== null ? ctype_digit($current) : ($found['key'] !== null && preg_match('/(^id_?|_id$|^id[A-Z]|Id$)/', $found['key']));

            $roles = [];
            $database = self::rolesFromDatabase();
            foreach ($database as $id => $name) {
                $roles[$byId ? (string) $id : $name] = ['value' => $byId ? (string) $id : $name, 'label' => $byId ? $name : null];
            }
            foreach ($found['roles'] as $role) {
                // Con números, el nombre que sale en el código ya va como etiqueta.
                if (! isset($roles[$role['value']]) && ! ($byId && in_array($role['value'], $database, true))) {
                    $roles[$role['value']] = ['value' => $role['value'], 'label' => $role['label']];
                }
            }

            foreach (array_slice($roles, 0, 50, true) as $value => $role) {
                self::$pending['roles'][(string) $value] = $role;
            }

            return (bool) $roles;
        }

        /**
         * [id => nombre] de la tabla de roles (roles, perfiles, tbl_roles, grupos...) de la base
         * del sistema, con su propia conexión PDO o mysqli si la dejó en una variable global (o
         * en una propiedad de un objeto o clase suya). [] si no la encuentra o algo falla.
         */
        private static function rolesFromDatabase(): array
        {
            $db = self::findConnection();
            if ($db === null) {
                return [];
            }

            try {
                $driver = $db instanceof \PDO ? $db->getAttribute(\PDO::ATTR_DRIVER_NAME) : 'mysql';
                $tables = self::query($db, $driver === 'pgsql'
                    ? 'select tablename from pg_tables where schemaname = any(current_schemas(false))'
                    : ($driver === 'sqlite' ? "select name from sqlite_master where type = 'table'"
                    : 'select table_name from information_schema.tables where table_schema = database()'));

                $scored = [];
                foreach ($tables as $row) {
                    $table = (string) $row[0];
                    $parts = preg_split('/_|(?<=[a-z])(?=[A-Z])/', $table) ?: [];
                    $parts = array_map('strtolower', $parts);
                    $joined = implode('', $parts);
                    // Las que unen usuarios con roles (usuario_rol) y las de permisos no son la lista.
                    if (array_intersect($parts, ['usuario', 'usuarios', 'user', 'users', 'permiso', 'permisos', 'permission', 'permissions'])) {
                        continue;
                    }
                    if (array_intersect($parts, ['rol', 'roles', 'role', 'perfil', 'perfiles', 'cargo', 'cargos', 'privilegio', 'privilegios'])
                        || in_array($joined, ['tipousuario', 'tiposusuario', 'tiposusuarios', 'usertypes', 'usertype', 'nivelesacceso'], true)) {
                        $scored[$table] = 2;
                    } elseif (array_intersect($parts, ['grupo', 'grupos', 'nivel', 'niveles', 'puesto', 'puestos'])) {
                        $scored[$table] = 1;
                    }
                }
                arsort($scored);

                foreach (array_keys($scored) as $table) {
                    $columns = [];
                    $info = $driver === 'sqlite'
                        ? self::query($db, 'pragma table_info('.self::quote($table, $driver).')')
                        : self::query($db, 'select column_name, data_type from information_schema.columns where table_name = '
                            .self::literal($table).($driver === 'pgsql' ? ' and table_schema = any(current_schemas(false))' : ' and table_schema = database()'));
                    foreach ($info as $column) {
                        $columns[strtolower((string) ($driver === 'sqlite' ? $column[1] : $column[0]))] = strtolower((string) ($driver === 'sqlite' ? $column[2] : $column[1]));
                    }
                    $base = preg_replace('/^(tbl_|tb_|t_|cat_)|e?s$/', '', strtolower($table));
                    $id = null;
                    foreach (['id', 'id_'.$base, $base.'_id', 'id'.$base, 'codigo', 'cod', 'code'] as $candidate) {
                        if (isset($columns[$candidate])) {
                            $id = $candidate;
                            break;
                        }
                    }
                    $name = null;
                    foreach (['nombre', 'name', 'nombre_'.$base, $base.'_nombre', 'descripcion', 'description', 'titulo', 'title', $base, 'slug'] as $candidate) {
                        if (isset($columns[$candidate]) && preg_match('/char|text|string/', $columns[$candidate])) {
                            $name = $candidate;
                            break;
                        }
                    }
                    if ($id === null || $name === null) {
                        continue;
                    }
                    $rows = self::query($db, 'select '.self::quote($id, $driver).', '.self::quote($name, $driver).' from '
                        .self::quote($table, $driver).' order by 1 limit 51');
                    if (! $rows || count($rows) > 50) {
                        continue;
                    }
                    $roles = [];
                    foreach ($rows as $row) {
                        if ($row[1] !== null && trim((string) $row[1]) !== '') {
                            $roles[(string) $row[0]] = substr(trim((string) $row[1]), 0, 100);
                        }
                    }
                    if ($roles) {
                        return $roles;
                    }
                }
            } catch (\Throwable $e) {
                return [];
            }

            return [];
        }

        /** La conexión PDO o mysqli del sistema: en una variable global o en una propiedad suya. */
        private static function findConnection()
        {
            $isConnection = function ($value) {
                return $value instanceof \PDO || $value instanceof \mysqli;
            };
            $holders = [];
            foreach ($GLOBALS as $value) {
                if ($isConnection($value)) {
                    return $value;
                }
                if (is_object($value)) {
                    $holders[] = $value;
                }
            }
            // $db = new Database(); con la conexión en $db->conn (aunque sea privada).
            foreach ($holders as $object) {
                foreach ((new \ReflectionObject($object))->getProperties() as $property) {
                    if (! $property->isStatic()) {
                        if (PHP_VERSION_ID < 80100) { // desde 8.1 no hace falta (y en 8.5 avisa de que está obsoleto)
                            $property->setAccessible(true);
                        }
                        // isInitialized() es de PHP 7.4: antes no hay propiedades con tipo sin iniciar.
                        if ((! method_exists($property, 'isInitialized') || $property->isInitialized($object)) && $isConnection($value = $property->getValue($object))) {
                            return $value;
                        }
                    }
                }
            }
            // class Conexion { private static $pdo; } en los archivos del sistema.
            foreach (get_declared_classes() as $class) {
                $reflection = new \ReflectionClass($class);
                $file = $reflection->getFileName();
                if (! $reflection->isUserDefined() || $file === false || strpos($file, __DIR__) !== 0 || $class === self::class) {
                    continue;
                }
                foreach ($reflection->getProperties(\ReflectionProperty::IS_STATIC) as $property) {
                    if (PHP_VERSION_ID < 80100) { // desde 8.1 no hace falta (y en 8.5 avisa de que está obsoleto)
                        $property->setAccessible(true);
                    }
                    if ((! method_exists($property, 'isInitialized') || $property->isInitialized()) && $isConnection($value = $property->getValue())) {
                        return $value;
                    }
                }
            }

            return null;
        }

        /** Filas (listas de valores) de una consulta de lectura, con PDO o mysqli. */
        private static function query($db, string $sql): array
        {
            if ($db instanceof \PDO) {
                $statement = $db->query($sql);
                if ($statement === false) {
                    return [];
                }
                $rows = $statement->fetchAll(\PDO::FETCH_NUM);
                $statement->closeCursor();

                return $rows ?: [];
            }
            $result = $db->query($sql);
            if (! $result instanceof \mysqli_result) {
                return [];
            }
            $rows = [];
            while ($row = $result->fetch_row()) {
                $rows[] = $row;
            }
            $result->free();

            return $rows;
        }

        private static function quote(string $name, string $driver): string
        {
            return $driver === 'mysql' ? '`'.str_replace('`', '``', $name).'`' : '"'.str_replace('"', '""', $name).'"';
        }

        private static function literal(string $value): string
        {
            return "'".str_replace("'", "''", $value)."'";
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
            self::menu(true);
            self::directions(true);
            if (self::byController()) {
                return self::scanControllers();
            }
            // En Laravel todo pasa por public/index.php: no hay páginas sueltas que sean módulos.
            if (self::isLaravel()) {
                return [];
            }

            $root = __DIR__;
            $files = [];
            $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                function (\SplFileInfo $file) {
                    return self::walkable($file);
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
                $module['description'] = substr(self::menuNote($module['key']).'Páginas: '.implode(', ', $module['pages']), 0, 1000);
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
         * ¿Puede conectarse? Hace falta la dirección, el token y PHP 7.1 o superior.
         */
        public static function active(): bool
        {
            return PHP_VERSION_ID >= 70100 && self::configured();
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

            if (PHP_VERSION_ID < 70100) {
                echo 'PHP '.PHP_VERSION." es muy antiguo: hace falta PHP 7.1 o superior.\n";

                return 1;
            }
            if (! self::configured()) {
                echo "Faltan la dirección del portal o el token al principio de flags.php.\n";

                return 1;
            }

            if (($_SERVER['argv'][1] ?? null) === 'roles') {
                return self::rolesCli(array_slice($_SERVER['argv'], 2));
            }

            if (self::isLaravel()) {
                echo "Este sistema es Laravel: flags.php solo mira la carpeta app/. Para Laravel conviene el paquete\n"
                    ."flags-client (en el portal, el zip de conexión para Laravel).\n";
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
            echo "\n".(self::byFolder() ? 'Módulos encontrados en las carpetas de los controllers'
                : (self::byController() ? 'Módulos encontrados en los controllers' : 'Módulos encontrados en las páginas')).': '.count($modules)."\n";
            $print = function ($parent, int $depth) use (&$print, $modules) {
                foreach ($modules as $key => $module) {
                    if (($module['parent'] ?? null) === $parent) {
                        $from = self::origins($key);
                        echo ($depth === 0 ? '  ' : str_repeat('   ', $depth).' └─ ')."{$module['name']}  ({$key})"
                            .($from ? '  ← '.implode('; ', array_slice($from, 0, 3)).(count($from) > 3 ? '; …' : '') : '')."\n";
                        $print($key, $depth + 1);
                    }
                }
            };
            $print(null, 0);
            if ($modules) {
                echo "  (← de dónde sale: menú «título», página, carpeta, controller o función del código)\n";
            }
            foreach (self::inversions($modules) as $pair) {
                echo 'Posible inversión: «'.self::modulePath($modules[$pair[0]]).'» y «'.self::modulePath($modules[$pair[1]])
                    ."» tienen los mismos nombres al revés. Mira de dónde sale cada uno: casi siempre el menú agrupa de una forma\n"
                    ."y las páginas o las carpetas del código de la otra.\n";
            }
            if (CONFIG['flags']) {
                echo 'Declarados en CONFIG: '.count(CONFIG['flags'])." flags o módulos.\n";
            }
            if ($sync !== null && $sync['ok']) {
                echo "Todo informado al portal.\n";
            }

            return 0;
        }

        /**
         * php flags.php roles: busca en el código los roles del sistema y los envía al portal.
         * php flags.php roles Admin 2=Cajero: envía esos tal cual (valor o valor=Nombre).
         */
        private static function rolesCli(array $args): int
        {
            $typed = self::parseRoles($args);
            if ($typed) {
                return self::sendRolesCli($typed);
            }

            $found = self::findRolesInCode();
            $key = CONFIG['role'] ?: ($found['key'] ?? null);
            echo "\nClave de \$_SESSION con el rol: ".($key !== null ? "'{$key}'".(CONFIG['role'] ? ' (de CONFIG)' : ' (usada en el código)') : 'no se encontró')."\n";

            $roles = $found['roles'];
            if ($roles) {
                echo 'Roles encontrados: '.count($roles)."\n";
                foreach ($roles as $role) {
                    echo '  '.$role['value'].($role['label'] !== null ? ' = '.$role['label'] : '').'   ('.$role['where'].")\n";
                }
            } else {
                echo "No se encontraron roles en el código (comparaciones con el rol ni volcados .sql de una tabla de roles).\n";
                if ($found['session']) {
                    echo 'Claves de $_SESSION que usa el sistema: '.implode(', ', array_slice(array_keys($found['session']), 0, 20))."\n";
                }
            }

            $interactive = function_exists('stream_isatty') && @stream_isatty(STDIN);
            if ($interactive) {
                echo "\n¿Enviar estos roles al portal? Enter = sí, n = no, o escribe otros separados por coma (valor o valor=Nombre):\n> ";
                $answer = trim((string) fgets(STDIN));
                if (strtolower($answer) === 'n') {
                    return 0;
                }
                if ($answer !== '' && ! in_array(strtolower($answer), ['s', 'si', 'sí', 'y', 'yes'], true)) {
                    $roles = self::parseRoles(explode(',', $answer));
                }
            }
            if (! $roles) {
                echo "\nNada que enviar. Para escribirlos: php flags.php roles Administrador Vendedor (o 1=Administrador 2=Vendedor)\n";

                return 1;
            }
            $result = self::sendRolesCli($roles);

            // Una clave que no está entre las que se buscan solas: hay que ponerla en CONFIG.
            if ($result === 0 && ! CONFIG['role'] && $key !== null && ! in_array($key, self::ROLE_KEYS, true)) {
                $save = $interactive;
                if ($interactive) {
                    echo "¿Guardar 'role' => '{$key}' en CONFIG de flags.php? Así se lee el rol de cada usuario [S/n]:\n> ";
                    $save = strtolower(trim((string) fgets(STDIN))) !== 'n';
                }
                $code = (string) file_get_contents(__FILE__);
                if ($save && is_writable(__FILE__) && substr_count($code, "        'role' => null,\n") === 1) {
                    file_put_contents(__FILE__, str_replace("        'role' => null,\n", "        'role' => ".var_export($key, true).",\n", $code));
                    echo "Guardado en CONFIG.\n";
                } else {
                    echo "Para que se lea el rol de cada usuario, poner en CONFIG de flags.php: 'role' => '{$key}',\n";
                }
            }

            return $result;
        }

        /** ["Admin", "2=Cajero"] -> [['value' => 'Admin', 'label' => null], ['value' => '2', 'label' => 'Cajero']] */
        private static function parseRoles(array $items): array
        {
            $roles = [];
            foreach ($items as $item) {
                $item = (string) $item;
                if ($item === '' || $item[0] === '-') {
                    continue;
                }
                $parts = array_map('trim', explode('=', $item, 2));
                if ($parts[0] !== '') {
                    $roles[$parts[0]] = ['value' => substr($parts[0], 0, 50), 'label' => isset($parts[1]) && $parts[1] !== '' ? substr($parts[1], 0, 100) : null, 'where' => 'escrito'];
                }
            }

            return array_values($roles);
        }

        private static function sendRolesCli(array $roles): int
        {
            $list = [];
            foreach (array_slice($roles, 0, 50) as $role) {
                $list[] = ['value' => (string) $role['value'], 'label' => $role['label']];
            }
            $response = self::request('POST', 'api/sync', ['flags' => [], 'roles' => $list, 'used' => []]);
            if ($response === null) {
                echo 'No se pudo conectar con '.CONFIG['url'].".\n";

                return 1;
            }
            if ($response['code'] < 200 || $response['code'] >= 300) {
                echo self::failure($response)."\n";

                return 1;
            }
            echo count($list)." roles enviados al portal: ya se pueden elegir en los flags.\n";

            return 0;
        }

        /** ¿El nombre (variable, clave o propiedad) es el de un rol? rol, id_perfil, tipoUsuario... */
        private static function isRoleName(string $name): bool
        {
            $parts = preg_split('/_|(?<=[a-z])(?=[A-Z])/', $name) ?: [];
            $parts = array_map('strtolower', $parts);
            $joined = implode('', $parts);
            if (in_array($joined, ['tipousuario', 'usertype', 'nivelacceso', 'idrol', 'idperfil', 'rolid', 'perfilid'], true)) {
                return true;
            }

            return (bool) array_intersect($parts, ['rol', 'role', 'roles', 'perfil', 'perfiles', 'cargo', 'privilegio', 'privilegios', 'usertype']);
        }

        /**
         * Roles que aparecen en el código: comparaciones con el rol ($_SESSION['rol'] == 'Admin',
         * $usuario->perfil === 2), in_array($rol, [...]), switch ($rol) { case ... } y volcados
         * .sql con INSERT INTO roles / perfiles (para el nombre de los que son un número).
         *
         * @return array{key: string|null, roles: list<array{value: string, label: string|null, where: string}>, session: array<string, int>}
         */
        private static function findRolesInCode(): array
        {
            $files = [];
            $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator(__DIR__, \FilesystemIterator::SKIP_DOTS),
                function (\SplFileInfo $file) {
                    return self::walkable($file);
                }
            ));
            foreach ($iterator as $file) {
                $extension = strtolower($file->getExtension());
                if (in_array($extension, ['php', 'sql'], true) && $file->getRealPath() !== __FILE__ && $file->getSize() < 5000000) {
                    $files[] = $file->getRealPath();
                }
                if (count($files) >= 3000) {
                    break;
                }
            }

            $id = '(?:\$|->|\[\s*[\'"])([A-Za-z_]\w*)[\'"]?\s*\]?';
            $compare = '(?:===?|!==?|<>)';
            $found = [];
            $session = [];
            $roleKeys = [];
            $tables = [];
            $add = function (string $value, string $where) use (&$found) {
                $value = trim($value);
                if ($value !== '' && strlen($value) <= 50 && ! isset($found[$value])) {
                    $found[$value] = ['value' => $value, 'label' => null, 'where' => $where];
                }
            };

            foreach ($files as $file) {
                $code = (string) @file_get_contents($file);
                $relative = str_replace('\\', '/', substr($file, strlen(__DIR__) + 1));
                $line = function (int $offset) use ($code, $relative): string {
                    return $relative.':'.(substr_count(substr($code, 0, $offset), "\n") + 1);
                };

                if (substr($file, -4) === '.sql') {
                    // INSERT INTO `roles` (`id`, `nombre`) VALUES (1, 'Administrador'), (2, 'Cajero');
                    if (preg_match_all('/INSERT\s+INTO\s+[`"]?(\w+)[`"]?\s*(?:\(([^)]*)\))?\s*VALUES\s*(.+?);\s*$/ims', $code, $inserts, PREG_SET_ORDER)) {
                        foreach ($inserts as $insert) {
                            if (! self::isRoleName($insert[1]) && ! in_array(strtolower($insert[1]), ['tipos_usuario', 'tipo_usuarios', 'user_types'], true)) {
                                continue;
                            }
                            $columns = $insert[2] !== '' ? array_map(function ($c) {
                                return strtolower(trim($c, " `\"\n\r\t"));
                            }, explode(',', $insert[2])) : [];
                            preg_match_all('/\(([^()]*)\)/', $insert[3], $tuples);
                            foreach ($tuples[1] as $tuple) {
                                $values = str_getcsv($tuple, ',', "'", '\\');
                                $values = array_map('trim', $values);
                                $idAt = $columns ? array_search('id', $columns, true) : false;
                                $nameAt = false;
                                foreach (['nombre', 'name', 'descripcion', 'description', 'rol', 'perfil', 'titulo', 'title', 'nombre_rol', 'nombre_perfil'] as $column) {
                                    if ($columns && ($at = array_search($column, $columns, true)) !== false) {
                                        $nameAt = $at;
                                        break;
                                    }
                                }
                                if ($idAt === false) {
                                    foreach ($values as $i => $value) {
                                        if (ctype_digit($value)) {
                                            $idAt = $i;
                                            break;
                                        }
                                    }
                                }
                                if ($nameAt === false) {
                                    foreach ($values as $i => $value) {
                                        if ($value !== '' && ! is_numeric($value) && strtoupper($value) !== 'NULL') {
                                            $nameAt = $i;
                                            break;
                                        }
                                    }
                                }
                                if ($idAt !== false && $nameAt !== false && isset($values[$idAt], $values[$nameAt])) {
                                    $tables[$values[$idAt]] = ['name' => substr($values[$nameAt], 0, 100), 'where' => $relative.' (tabla '.$insert[1].')'];
                                }
                            }
                        }
                    }

                    continue;
                }

                // Claves de $_SESSION (la última: $_SESSION['usuario']['rol'] -> rol).
                if (preg_match_all('/\$_SESSION\s*((?:\[\s*[\'"][\w-]+[\'"]\s*\])+)/', $code, $keys)) {
                    foreach ($keys[1] as $chain) {
                        preg_match_all('/[\'"]([\w-]+)[\'"]/', $chain, $names);
                        $last = end($names[1]);
                        $session[$last] = ($session[$last] ?? 0) + 1;
                        if (self::isRoleName($last)) {
                            $roleKeys[$last] = ($roleKeys[$last] ?? 0) + 1;
                        }
                    }
                }

                // $rol == 'Admin', $_SESSION['perfil'] === 2, 'Admin' == $usuario->rol
                $patterns = [
                    '/'.$id.'\s*'.$compare.'\s*(?:([\'"])([^\'"\r\n]{1,50})\2|(\d{1,4})\b)/',
                    '/(?:([\'"])([^\'"\r\n]{1,50})\1|\b(\d{1,4}))\s*'.$compare.'\s*(?:\$_SESSION\s*\[\s*[\'"]|\$\w+\s*\[\s*[\'"]|\$\w+->|\$)([A-Za-z_]\w*)/',
                ];
                if (preg_match_all($patterns[0], $code, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                    foreach ($matches as $match) {
                        if (self::isRoleName($match[1][0])) {
                            $add(isset($match[4]) && $match[4][0] !== '' ? $match[4][0] : $match[3][0], $line($match[0][1]));
                        }
                    }
                }
                if (preg_match_all($patterns[1], $code, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                    foreach ($matches as $match) {
                        if (self::isRoleName($match[4][0])) {
                            $add($match[2][0] !== '' ? $match[2][0] : $match[3][0], $line($match[0][1]));
                        }
                    }
                }
                // in_array($_SESSION['rol'], ['Admin', 'Jefe'])
                if (preg_match_all('/in_array\s*\(\s*[^,]*?'.$id.'\s*,\s*(?:array\s*\(|\[)([^\])]*)/', $code, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                    foreach ($matches as $match) {
                        if (self::isRoleName($match[1][0]) && preg_match_all('/([\'"])([^\'"\r\n]{1,50})\1|\b(\d{1,4})\b/', $match[2][0], $values, PREG_SET_ORDER)) {
                            foreach ($values as $value) {
                                $add(isset($value[3]) ? $value[3] : $value[2], $line($match[0][1]));
                            }
                        }
                    }
                }
                // switch ($rol) { case 'Admin': ... }
                if (preg_match_all('/switch\s*\(\s*[^)]*?'.$id.'\s*\)\s*\{/', $code, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                    foreach ($matches as $match) {
                        if (! self::isRoleName($match[1][0])) {
                            continue;
                        }
                        $start = $match[0][1] + strlen($match[0][0]);
                        $depth = 1;
                        $end = $start;
                        for ($length = strlen($code); $end < $length && $depth > 0; $end++) {
                            $depth += $code[$end] === '{' ? 1 : ($code[$end] === '}' ? -1 : 0);
                        }
                        $body = substr($code, $start, $end - $start);
                        if (preg_match_all('/\bcase\s+(?:([\'"])([^\'"\r\n]{1,50})\1|(\d{1,4}))\s*:/', $body, $cases, PREG_SET_ORDER)) {
                            foreach ($cases as $case) {
                                $add(isset($case[3]) ? $case[3] : $case[2], $line($match[0][1]));
                            }
                        }
                    }
                }
            }

            arsort($roleKeys);
            $key = $roleKeys ? (string) key(array_slice($roleKeys, 0, 1, true)) : null;

            // Los números son ids de la tabla de roles: su nombre del volcado .sql.
            foreach ($found as $value => $role) {
                if (isset($tables[$value])) {
                    $found[$value]['label'] = $tables[$value]['name'];
                }
            }
            // Sin comparaciones en el código, la tabla del volcado: por número si la sesión
            // guarda el id del rol (id_rol, perfil_id...), si no por nombre.
            if (! $found && $tables) {
                $byId = $key !== null && preg_match('/(^id_?|_id$|^id[A-Z]|Id$)/', $key);
                foreach ($tables as $value => $table) {
                    $found[$byId ? (string) $value : $table['name']] = $byId
                        ? ['value' => (string) $value, 'label' => $table['name'], 'where' => $table['where']]
                        : ['value' => $table['name'], 'label' => null, 'where' => $table['where']];
                }
            }
            arsort($session);

            return ['key' => $key, 'roles' => array_values($found), 'session' => $session];
        }

        private static function fetch(string $user, ?string $role, ?string $email = null, ?string $name = null): array
        {
            $result = ['ok' => false, 'error' => null, 'status' => null, 'user' => $user, 'role' => $role, 'flags' => [], 'notices' => []];

            if (! self::active()) {
                return array_merge($result, ['error' => 'Sin conexión: falta el token o PHP es anterior a 7.1.']);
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
                // PHP 8.4+ da las cabeceras con una función; antes, en $http_response_header
                // (leída por nombre: escrita tal cual, PHP 8.5 avisa de que está obsoleta).
                $responseHeaders = function_exists('http_get_last_response_headers')
                    ? (array) http_get_last_response_headers() : (array) (get_defined_vars()['http_response_header'] ?? []);
                $code = isset($responseHeaders[0]) && preg_match('#\s(\d{3})\s#', $responseHeaders[0].' ', $m) ? (int) $m[1] : 0;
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

        /** ¿Los módulos salen de los controllers ('controller' o 'carpeta')? */
        private static function byController(): bool
        {
            return in_array(CONFIG['by'] ?? 'pages', ['controller', 'carpeta', 'folder'], true) && CONFIG['modules'];
        }

        /** ¿Agrupados por la carpeta del controller? */
        private static function byFolder(): bool
        {
            return in_array(CONFIG['by'] ?? 'pages', ['carpeta', 'folder'], true) && CONFIG['modules'];
        }

        /**
         * Módulos de los controllers: uno por controller y un submódulo por cada función.
         *
         * @return array<string, array{key: string, name: string, description: string, default: bool, parent: string|null}>
         */
        private static function scanControllers(): array
        {
            $modules = [];
            $folders = [];
            foreach (self::controllers(true) as $controller) {
                $own = self::controllerModules($controller, null);
                $entries = $own;
                foreach ($controller['methods'] as $method) {
                    $entries += self::controllerModules($controller, $method);
                }
                foreach ($entries as $key => $module) {
                    $modules[$key] = $modules[$key] ?? $module + ['description' => ''];
                }

                // El último de $own es el del controller (o la carpeta, si se llaman igual).
                $keys = array_keys($own);
                $controllerKey = end($keys);
                $modules[$controllerKey]['description'] = 'Controller '.$controller['class'].' ('.$controller['file'].'). Funciones: '
                    .implode(', ', $controller['methods']);
                if (count($keys) > 1) {
                    $folders[$keys[0]][] = $controller['class'];
                }
                $functions = [];
                foreach ($controller['methods'] as $method) {
                    $functions[key(array_slice(self::controllerModules($controller, $method), -1, 1, true))][] = "{$controller['class']}::{$method}";
                }
                foreach ($functions as $key => $names) {
                    if ($key !== $controllerKey) {
                        $modules[$key]['description'] = (count($names) > 1 ? 'Funciones ' : 'Función ')
                            .implode(' y ', $names)." ({$controller['file']})";
                    }
                }
            }
            foreach ($folders as $key => $classes) {
                $modules[$key]['description'] = trim('Carpeta con los controllers '.implode(', ', $classes).'. '.$modules[$key]['description']);
            }
            foreach ($modules as $key => $module) {
                $modules[$key]['description'] = substr(self::menuNote($key).$module['description'], 0, 1000);
            }

            // Primero los de arriba: si hay que recortar, que nada quede sin su padre.
            $depth = function (array $module) use ($modules) {
                $level = 0;
                for ($parent = $module['parent']; $parent !== null && $level < 5; $parent = $modules[$parent]['parent'] ?? null) {
                    $level++;
                }

                return $level;
            };
            uasort($modules, function (array $a, array $b) use ($depth) {
                return [$depth($a), $a['key']] <=> [$depth($b), $b['key']];
            });
            $modules = array_slice($modules, 0, 190, true);
            ksort($modules);

            return $modules;
        }

        /**
         * Módulo del controller y, si se da, el de la función, primero el de arriba. Con
         * 'carpeta', delante va el de la carpeta: carpeta › controller › función.
         *
         * @return array<string, array{key: string, name: string, default: bool, parent: string|null}>
         */
        private static function controllerModules(array $controller, ?string $method): array
        {
            $levels = [];
            $menu = self::menu();
            $labels = $menu['controllers'][$controller['class']] ?? null;
            if ($labels !== null) {
                // En el menú: sus títulos en vez de la carpeta y el controller.
                $levels = self::labelLevels($labels);
            } else {
                $folder = self::byFolder() ? ($controller['folder'] ?? null) : null;
                if ($folder) {
                    $levels[] = ['words' => $folder, 'label' => ucfirst(implode(' ', $folder)), 'source' => 'carpeta '.dirname($controller['file']).'/'];
                }
                // ventas/VentasController.php: el controller es la propia carpeta.
                if (! $folder || self::singularWords($folder) !== self::singularWords($controller['words'])) {
                    $levels[] = ['words' => $controller['words'], 'label' => $controller['label'], 'source' => 'controller '.$controller['class'].' ('.$controller['file'].')'];
                }
            }
            if ($method !== null && (CONFIG['submodules'] ?? true)) {
                $group = self::METHOD_GROUPS[strtolower($method)] ?? null;
                $words = $group !== null ? [$group] : self::nameWords($method);
                $levels[] = [
                    'words' => $words,
                    'label' => $menu['functions'][$controller['class'].'::'.$method]
                        ?? self::METHOD_LABELS[$group ?? strtolower($method)] ?? ucfirst(implode(' ', $words)),
                    'source' => 'función '.$controller['class'].'::'.$method,
                ];
            }

            return self::buildLevels($levels);
        }

        /**
         * Módulos de una cadena de niveles, primero el de arriba: cada uno dentro del anterior.
         *   [['words' => ['ventas'], 'label' => 'Ventas'], ['words' => ['facturas'], 'label' => 'Facturas']]
         *   -> 'modulo-ventas' (Módulo Ventas) › 'modulo-ventas-facturas' (Submódulo Ventas › Facturas)
         *
         * @return array<string, array{key: string, name: string, default: bool, parent: string|null}>
         */
        private static function buildLevels(array $levels): array
        {
            $levels = self::orient($levels);
            $modules = [];
            $words = [];
            $labels = [];
            $parent = null;
            foreach ($levels as $i => $level) {
                $words = array_merge($words, $level['words']);
                $labels[] = $level['label'];
                $key = substr(self::PREFIX.implode('-', $words), 0, 100);
                $modules[$key] = [
                    'key' => $key,
                    'name' => $i === 0 ? 'Módulo '.$labels[0] : 'Submódulo '.implode(' › ', $labels),
                    'default' => true,
                    'parent' => $parent,
                ];
                if (isset($level['source'])) {
                    self::$origins[$key][$level['source']] = true;
                }
                $parent = $key;
            }

            return $modules;
        }

        /** "Reportes" -> "reporte", "Notas de crédito" -> "nota-de-credito" (sin tildes ni plurales). */
        private static function normalize(string $label): string
        {
            return implode('-', array_map(function ($word) {
                return self::singular($word);
            }, self::words(strtr($label, self::ACCENTS))));
        }

        /**
         * Pone el módulo y el submódulo en el orden de la mayoría: si el menú agrupa
         * "Reportes › Ventas" y la página ventas/reportes.php dice lo contrario, se le da la
         * vuelta (con los nombres como los escribe el menú) para que todo vaya en el mismo
         * sentido. Las funciones de un controller siempre quedan abajo.
         */
        private static function orient(array $levels): array
        {
            if (! (CONFIG['majority'] ?? true) || count($levels) < 2) {
                return $levels;
            }
            foreach ([0, 1] as $i) {
                if (strpos($levels[$i]['source'] ?? '', 'función ') === 0) {
                    return $levels;
                }
            }
            $order = self::directions();
            [$keep, $reason] = self::order(self::normalize($levels[0]['label']), self::normalize($levels[1]['label']));
            if ($keep) {
                return $levels;
            }

            $source = ($levels[1]['source'] ?? 'código')." (se le dio la vuelta: {$reason})";
            $swapped = [$levels[1], $levels[0]];
            // Si el par girado es una opción del menú, con sus nombres ("venta" de la página ->
            // "Ventas"), para que vaya al mismo módulo. Si no, como en las demás páginas.
            $inMenu = isset($order['menu'][self::normalize($swapped[0]['label']).'|'.self::normalize($swapped[1]['label'])]);
            foreach ($swapped as $i => $level) {
                $spelling = $inMenu ? ($order['spelling'][self::normalize($level['label'])] ?? null) : null;
                if ($spelling !== null) {
                    $level['words'] = $spelling['words'];
                    $level['label'] = $spelling['label'];
                }
                $level['source'] = $source;
                $swapped[$i] = $level;
            }

            return array_merge($swapped, array_slice($levels, 2));
        }

        /**
         * ¿El par va en este orden ($parent › $child)? Cada par tiene un solo orden en todo el
         * sistema, así que nunca quedan "Reportes › Ventas" y "Ventas › Reportes" a la vez:
         * 1. lo que diga el menú, haya las páginas que haya; 2. si no, la mayoría del código
         * (páginas y carpetas); 3. si empatan, arriba el nombre más general (el que agrupa más
         * cosas); 4. y si no, el orden alfabético. Un par que solo aparece en un sentido no se toca.
         *
         * @return array [¿se deja así?, por qué se le da la vuelta]
         */
        private static function order(string $parent, string $child): array
        {
            $order = self::directions();
            foreach (['menu' => 'el menú', 'code' => 'el código'] as $bucket => $who) {
                $kept = $order[$bucket][$parent.'|'.$child] ?? 0;
                $reversed = $order[$bucket][$child.'|'.$parent] ?? 0;
                if ($kept !== $reversed) {
                    return [$kept > $reversed, "{$who} lo ordena al revés, {$reversed} votos contra {$kept}"];
                }
            }
            if (! isset($order['menu'][$child.'|'.$parent]) && ! isset($order['code'][$child.'|'.$parent])) {
                return [true, ''];
            }
            $partners = function ($name) use ($order) {
                return count($order['partners'][$name] ?? []);
            };
            if ($partners($parent) !== $partners($child)) {
                return [$partners($parent) > $partners($child), "empate: «{$child}» agrupa más cosas que «{$parent}»"];
            }

            return [strcmp($parent, $child) <= 0, 'empate: por orden alfabético'];
        }

        /**
         * Votos de cada par de nombres en cada sentido, del menú ('menu', 3 por opción) y del
         * código ('code', 1 por página o controller), con qué nombres va cada uno ('partners')
         * y cómo escribe el menú cada nombre ('spelling'). Se guarda 5 minutos.
         */
        private static function directions(bool $fresh = false): array
        {
            if (self::$order !== null && ! $fresh) {
                return self::$order;
            }
            $empty = ['menu' => [], 'code' => [], 'partners' => [], 'spelling' => []];
            $cached = $fresh ? null : self::cacheGet('order:v2');
            if (is_array($cached) && isset($cached['menu'], $cached['code'], $cached['partners'], $cached['spelling'])) {
                return self::$order = $cached;
            }

            // Mientras se cuentan, sin orden (el menú y las páginas se leen como vienen).
            self::$order = $empty;
            $votes = $empty;
            $spelling = [];
            $add = function (array $names, int $weight, $bucket = 'code') use (&$votes) {
                $names = array_values(array_filter(array_map(function ($name) {
                    return self::normalize((string) $name);
                }, $names)));
                for ($i = 0; $i + 1 < count($names); $i++) {
                    $a = $names[$i];
                    $b = $names[$i + 1];
                    if ($a !== $b) {
                        $votes[$bucket][$a.'|'.$b] = ($votes[$bucket][$a.'|'.$b] ?? 0) + $weight;
                        $votes['partners'][$a][$b] = true;
                        $votes['partners'][$b][$a] = true;
                    }
                }
            };

            $menu = self::menu();
            foreach (array_merge(array_values($menu['pages']), array_values($menu['controllers'])) as $labels) {
                $add($labels, 3, 'menu');
                foreach ($labels as $label) {
                    $spelling[self::normalize((string) $label)] = $spelling[self::normalize((string) $label)]
                        ?? ['words' => self::words(strtr((string) $label, self::ACCENTS)), 'label' => (string) $label];
                }
            }

            if (self::byController()) {
                foreach (self::controllers() as $controller) {
                    if (! empty($controller['folder'])) {
                        $add([implode(' ', $controller['folder']), $controller['label']], 1);
                    }
                }
            } elseif (! self::isLaravel()) {
                $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
                    new \RecursiveDirectoryIterator(__DIR__, \FilesystemIterator::SKIP_DOTS),
                    function (\SplFileInfo $file) {
                        return self::walkable($file);
                    }
                ));
                $count = 0;
                foreach ($iterator as $file) {
                    if (strtolower($file->getExtension()) !== 'php' || $file->getRealPath() === __FILE__ || ++$count > 3000) {
                        continue;
                    }
                    $add(array_map(function ($words) {
                        return implode(' ', $words);
                    }, self::moduleWords((string) $file->getRealPath())), 1);
                }
            }

            $votes['spelling'] = $spelling;
            self::$order = $votes;
            self::cachePut('order:v2', self::$order, 300);

            return self::$order;
        }

        /** De dónde sale un módulo: ['menú «Ventas»', 'página ventas/facturas.php']. */
        private static function origins(string $key): array
        {
            return array_keys(self::$origins[$key] ?? []);
        }

        /** "Sale del menú: «Ventas». " para la descripción en el portal, o "" si no sale del menú. */
        private static function menuNote(string $key): string
        {
            $menu = array_values(array_filter(self::origins($key), function ($origin) {
                return strpos($origin, 'menú ') === 0;
            }));

            return $menu ? 'Sale del menú: '.implode(', ', array_map(function ($origin) {
                return substr($origin, strlen('menú '));
            }, $menu)).'. ' : '';
        }

        /** "Submódulo Reportes › Ventas" -> "Reportes › Ventas" */
        private static function modulePath(array $module): string
        {
            return (string) preg_replace('/^(Sub)?[mM]ódulo /u', '', $module['name']);
        }

        /**
         * Submódulos invertidos: el mismo par de nombres en los dos sentidos ("Reportes › Ventas"
         * y "Ventas › Reportes"). Pares de keys.
         */
        private static function inversions(array $modules): array
        {
            $normalize = function (string $label): string {
                return implode('-', self::singularWords(self::words(strtr($label, self::ACCENTS))));
            };
            $pairs = [];
            $paths = [];
            foreach ($modules as $key => $module) {
                $path = explode(' › ', self::modulePath($module));
                if (count($path) >= 2) {
                    $a = $normalize($path[count($path) - 2]);
                    $b = $normalize($path[count($path) - 1]);
                    $paths[$key] = [$a, $b];
                    $pairs[$a.'|'.$b][] = $key;
                }
            }
            $found = [];
            foreach ($paths as $key => $path) {
                foreach ($pairs[$path[1].'|'.$path[0]] ?? [] as $other) {
                    if ($key < $other) {
                        $found[] = [$key, $other];
                    }
                }
            }

            return $found;
        }

        /** Títulos del menú como niveles: "Facturación" -> words ['facturacion']. */
        private static function labelLevels(array $labels): array
        {
            return array_map(function ($label) {
                return ['words' => self::words(strtr((string) $label, self::ACCENTS)), 'label' => (string) $label, 'source' => 'menú «'.$label.'»'];
            }, $labels);
        }

        /**
         * El menú del sistema (ver MenuParser), leído de sus archivos (se guarda una hora):
         *   'pages'       => ['ventas/facturas.php' => ['Ventas', 'Facturas']]
         *   'modules'     => ['modulo-factura' => ['Ventas', 'Facturas']]   módulo de cada página del menú
         *   'controllers' => ['FacturaController' => ['Ventas', 'Facturas']] la primera opción que lleva a él
         *   'functions'   => ['FacturaController::anuladas' => 'Facturas anuladas']   otras opciones a él
         */
        private static function menu(bool $fresh = false): array
        {
            static $menu = null;
            $empty = ['pages' => [], 'modules' => [], 'controllers' => [], 'functions' => []];
            if (! (CONFIG['menu'] ?? true) || ! CONFIG['modules']) {
                return $empty;
            }
            if ($menu !== null && ! $fresh) {
                return $menu;
            }
            $cached = $fresh ? null : self::cacheGet('menu:v1');
            if (is_array($cached)) {
                return $menu = $cached + $empty;
            }

            $menu = $empty; // mientras se lee: nada de lo que se consulte ahora sale del menú
            $read = $empty;
            foreach (self::menuFiles() as $file => $wholeFile) {
                foreach (MenuParser::parse((string) @file_get_contents($file), $wholeFile) as $link) {
                    $target = self::hrefTarget($link['href'], $file);
                    if ($target === null) {
                        continue;
                    }
                    if (isset($target['page'])) {
                        $read['pages'][$target['page']] = $read['pages'][$target['page']] ?? $link['labels'];
                        $read['modules'][$target['module']] = $read['modules'][$target['module']] ?? $link['labels'];

                        continue;
                    }
                    $class = $target['controller']['class'];
                    if (! isset($read['controllers'][$class])) {
                        $read['controllers'][$class] = $link['labels'];
                    } elseif ($read['controllers'][$class] !== $link['labels'] && $target['method'] !== null) {
                        $read['functions'][$class.'::'.$target['method']] = $read['functions'][$class.'::'.$target['method']] ?? (string) end($link['labels']);
                    }
                }
            }
            self::cachePut('menu:v1', $read, 3600);

            return $menu = $read;
        }

        /**
         * Archivos donde buscar el menú: primero los que lo parecen (menu.php, sidebar.php,
         * header.php, plantillas...), que si se llaman menu/sidebar/nav se leen enteros.
         *
         * @return array<string, bool> archivo => ¿el archivo entero es un menú?
         */
        private static function menuFiles(): array
        {
            $first = [];
            $rest = [];
            $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator(__DIR__, \FilesystemIterator::SKIP_DOTS),
                function (\SplFileInfo $file) {
                    return self::walkable($file);
                }
            ));
            foreach ($iterator as $file) {
                if (! in_array(strtolower($file->getExtension()), ['php', 'html', 'htm', 'phtml', 'tpl'], true)
                    || $file->getRealPath() === __FILE__ || $file->getSize() > 400000) {
                    continue;
                }
                $path = (string) $file->getRealPath();
                $relative = strtolower(substr($path, strlen(__DIR__) + 1));
                if (preg_match('/menu|sidebar|nav|aside|barra|lateral/', basename($relative))) {
                    $first[$path] = true;
                } elseif (preg_match('/header|cabecera|encabezado|layout|plantilla|template|partial|includes?\//', $relative)) {
                    $first[$path] = false;
                } else {
                    $rest[$path] = false;
                }
                if (count($first) + count($rest) >= 3000) {
                    break;
                }
            }
            ksort($first);
            ksort($rest);

            return $first + $rest;
        }

        /**
         * A qué lleva un enlace del menú, visto desde el archivo donde está:
         *   "ventas/facturas.php"          -> ['page' => 'ventas/facturas.php', 'module' => 'modulo-venta-factura']
         *   "index.php?c=factura&a=listar" -> ['controller' => [...FacturaController], 'method' => 'listar']
         *   "<?= BASE_URL ?>/factura/listar" -> lo mismo (URL amigable)
         * null si no lleva a nada del sistema (o a algo que nunca es un módulo: login, salir...).
         */
        private static function hrefTarget(string $href, string $from): ?array
        {
            $href = trim((string) preg_replace('/<\?.*?(\?>|$)|\{\{.*?\}\}/s', '', $href));
            $parts = parse_url($href);
            if ($parts === false) {
                return null;
            }
            $path = rawurldecode((string) ($parts['path'] ?? ''));
            $query = [];
            parse_str((string) ($parts['query'] ?? ''), $query);

            // El archivo al que lleva: junto al menú, desde la raíz, o sin la carpeta del sistema
            // delante (/pos/ventas.php -> ventas.php).
            $file = null;
            if ($path !== '' && ! preg_match('/[$<>]/', $path)) {
                $segments = array_values(array_filter(explode('/', $path), 'strlen'));
                $candidates = [dirname($from).'/'.$path, __DIR__.'/'.implode('/', $segments)];
                while (count($segments) > 1) {
                    array_shift($segments);
                    $candidates[] = __DIR__.'/'.implode('/', $segments);
                }
                foreach ($candidates as $candidate) {
                    $real = realpath($candidate);
                    if ($real !== false && is_file($real) && strpos($real, __DIR__.'/') === 0) {
                        $file = $real;
                        break;
                    }
                }
            }

            if (self::byController()) {
                $values = [];
                foreach ($query as $name => $value) {
                    if (is_string($name) && is_scalar($value) && (string) $value !== '') {
                        $values[$name] = (string) $value;
                    }
                }
                if ($file === null) {
                    $i = 0;
                    foreach (explode('/', $path) as $segment) {
                        if ($segment !== '' && ! preg_match('/\.php$/i', $segment) && $i < 6) {
                            $values['#'.$i++] = $segment;
                        }
                    }
                }
                [$controller, $method] = self::requestedController($file ?? __DIR__.'/index.php', $values);

                return $controller !== null ? ['controller' => $controller, 'method' => $method] : null;
            }

            if ($file === null || ! preg_match('/\.php$/i', $file)) {
                return null;
            }
            $levels = self::moduleWords($file);
            if (! $levels) {
                return null;
            }

            return ['page' => substr($file, strlen(__DIR__) + 1), 'module' => self::PREFIX.implode('-', array_merge(...$levels))];
        }

        /**
         * Controller y función que atiende esta visita, sin adivinar nombres de parámetros.
         * [null, null] si no es de ningún controller (entonces la página no se bloquea).
         * En este orden:
         *   1. CONFIG['controller_param'] / CONFIG['action_param'], si están puestos.
         *   2. Se entró directo al archivo del controller: controllers/VentasController.php?a=anular
         *   3. Lo aprendido en visitas anteriores (ver learn()): ?pagina=facturas -> FacturaController.
         *   4. Un valor de la petición que es el nombre de un controller, en cualquier parámetro
         *      (?c=ventas, ?modulo=ventas, ?xyz=ventas) o tramo de la URL (/ventas/anular).
         * La función, igual: el valor que coincide con una función de ESE controller.
         *
         * @return array{0: array|null, 1: string|null}
         */
        private static function requestedController(string $script, ?array $values = null): array
        {
            $values = $values ?? self::requestValues();

            // 1. Configurado a mano.
            if (CONFIG['controller_param'] ?? null) {
                $name = $values[CONFIG['controller_param']] ?? null;
                $controller = $name !== null ? self::findController($name) : null;

                return $controller ? [$controller, self::methodFromRequest($controller, $values, CONFIG['controller_param'])] : [null, null];
            }

            // 2. El propio archivo del controller.
            $real = realpath($script) ?: $script;
            foreach (self::controllers() as $controller) {
                if (__DIR__.'/'.$controller['file'] === $real) {
                    return [$controller, self::methodFromRequest($controller, $values, null)];
                }
            }

            // 3. Lo aprendido: un parámetro que en otras visitas llevó a controllers distintos.
            $learned = self::learned();
            foreach ($learned['routes'] as $name => $routes) {
                if (isset($values[$name], $routes[$values[$name]]) && $routes[$values[$name]] !== '!' && self::isRouter($routes)) {
                    $controller = self::findController($routes[$values[$name]]);
                    if ($controller !== null) {
                        return [$controller, self::methodFromRequest($controller, $values, $name)];
                    }
                }
            }

            // 4. Un valor que nombra a un controller: primero el parámetro aprendido, luego los
            // nombres de siempre (controller, c, modulo...), luego cualquier otro y la URL.
            $order = array_unique(array_merge(
                $learned['controller'] !== null ? [$learned['controller']] : [],
                self::CONTROLLER_PARAMS,
                array_keys($values)
            ));
            foreach ($order as $name) {
                if (! isset($values[$name])) {
                    continue;
                }
                $controller = self::findController($values[$name]);
                if ($controller !== null) {
                    return [$controller, self::methodFromRequest($controller, $values, $name)];
                }
            }

            return [null, null];
        }

        /**
         * La función pedida de un controller: el valor de la petición que coincide con una de
         * sus funciones (primero el parámetro aprendido y los de siempre: action, accion, a,
         * op...; luego cualquiera y el tramo de URL siguiente). Sin ninguno, "index" si existe.
         */
        private static function methodFromRequest(array $controller, array $values, ?string $controllerParam): ?string
        {
            if (CONFIG['action_param'] ?? null) {
                return self::findMethod($controller, $values[CONFIG['action_param']] ?? null);
            }
            $learned = self::learned()['action'];
            $names = array_keys($values);
            // El tramo de URL que sigue al del controller: /ventas/anular.
            $next = $controllerParam !== null && preg_match('/^#(\d+)$/', $controllerParam, $m) ? ['#'.($m[1] + 1)] : [];
            $order = array_unique(array_merge($learned !== null ? [$learned] : [], $next, self::ACTION_PARAMS, $names));
            foreach ($order as $name) {
                if ($name === $controllerParam || ! isset($values[$name])) {
                    continue;
                }
                $method = self::findMethod($controller, $values[$name], false);
                if ($method !== null) {
                    return $method;
                }
            }

            return self::findMethod($controller, null);
        }

        /**
         * Valores de la petición que pueden nombrar un controller o una función: los de
         * $_GET y $_POST (cortos) y los tramos de la URL amigable como '#0', '#1'...
         *   /pos/index.php/ventas/anular?id=5  ->  ['id' => '5', '#0' => 'ventas', '#1' => 'anular']
         *
         * @return array<string, string>
         */
        private static function requestValues(): array
        {
            $values = [];
            foreach (array_merge($_POST, $_GET) as $name => $value) {
                // Solo nombres que no son números: PHP convertiría "5" en 5 al usarlo de clave.
                if (! is_int($name) && $name !== '' && $name[0] !== '#'
                    && is_scalar($value) && ! is_bool($value) && (string) $value !== '' && strlen((string) $value) <= 60) {
                    $values[$name] = (string) $value;
                }
            }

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
            foreach (array_slice($segments, 0, 6) as $i => $segment) {
                $values['#'.$i] = $segment;
            }

            return $values;
        }

        /**
         * Lo aprendido en visitas anteriores sobre cómo este sistema elige el controller:
         *   'controller' => parámetro con el nombre del controller ('m', 'opcion'...), o null
         *   'action'     => parámetro con el nombre de la función, o null
         *   'routes'     => [parámetro => [valor => clase del controller, o '!' si llevó a dos distintos]]
         *
         * @return array{controller: string|null, action: string|null, routes: array<string, array<string, string>>}
         */
        private static function learned(): array
        {
            static $learned = null;
            if ($learned === null) {
                $cached = self::cacheGet('route:learned');
                $learned = (is_array($cached) ? $cached : []) + ['controller' => null, 'action' => null, 'routes' => []];
            }

            return $learned;
        }

        /**
         * ¿Este parámetro elige el controller? Si con valores distintos llevó a dos o más
         * controllers distintos y nunca un mismo valor a dos distintos (así ?id=5 o ?lang=es
         * no cuentan aunque se hayan visto en una página de controller).
         */
        private static function isRouter(array $routes): bool
        {
            if (in_array('!', $routes, true)) {
                return false;
            }

            return count(array_unique($routes)) >= 2;
        }

        /**
         * Al terminar la visita: qué controller se cargó DE VERDAD (get_included_files) y qué
         * parámetro de la petición lo indicaba. Así el sistema enseña solo cómo elige sus
         * controllers, aunque use nombres que no se parecen ('?p=fact' -> FacturaController),
         * y las siguientes visitas se bloquean bien desde el principio.
         */
        private static function learn(): void
        {
            if (PHP_SAPI === 'cli') {
                return;
            }
            $included = array_flip(array_map(function ($file) {
                return realpath($file) ?: $file;
            }, get_included_files()));
            $loaded = [];
            foreach (self::controllers() as $controller) {
                if (isset($included[__DIR__.'/'.$controller['file']])) {
                    $loaded[$controller['class']] = $controller;
                }
            }
            // Ninguno, o varios (¿cuál atendía?): no se aprende nada de esta visita.
            if (count($loaded) !== 1) {
                return;
            }
            $controller = reset($loaded);
            $values = self::requestValues();
            $learned = self::learned();
            $before = json_encode($learned);

            // Parámetros con el nombre del controller y de la función.
            $controllerParam = null;
            foreach ($values as $name => $value) {
                if ($name[0] !== '#' && in_array(self::compact($value), $controller['aliases'], true)) {
                    $controllerParam = $name;
                    break;
                }
            }
            if ($controllerParam !== null) {
                $learned['controller'] = $controllerParam;
            }
            foreach ($values as $name => $value) {
                if ($name !== $controllerParam && $name[0] !== '#' && self::findMethod($controller, $value, false) !== null
                    && ! in_array(self::compact($value), ['index'], true)) {
                    $learned['action'] = $name;
                    break;
                }
            }

            // Valores que no se parecen al controller: se anota qué controller abrió cada uno.
            if ($controllerParam === null) {
                foreach ($values as $name => $value) {
                    if ($name[0] === '#' || count($learned['routes']) >= 20 && ! isset($learned['routes'][$name])) {
                        continue;
                    }
                    $routes = $learned['routes'][$name] ?? [];
                    if (isset($routes[$value]) && $routes[$value] !== $controller['class']) {
                        $routes[$value] = '!';
                    } elseif (! isset($routes[$value]) && count($routes) < 300) {
                        $routes[$value] = $controller['class'];
                    }
                    $learned['routes'][$name] = $routes;
                }
            }

            if (json_encode($learned) !== $before) {
                self::cachePut('route:learned', $learned, 90 * 86400);
            }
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

        /**
         * La función de un controller por su nombre ("anular", "Anular", "ver_detalle"...).
         * Sin nombre (o si no existe y $index es true), "index" si el controller la tiene.
         */
        private static function findMethod(array $controller, ?string $method, bool $index = true): ?string
        {
            foreach ($method !== null ? [$method] : [] as $wanted) {
                foreach ($controller['methods'] as $name) {
                    if (self::compact($name) === self::compact($wanted)) {
                        return $name;
                    }
                }
            }
            if ($method !== null && ! $index) {
                return null;
            }
            foreach ($controller['methods'] as $name) {
                if (strtolower($name) === 'index') {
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
            $cached = $fresh ? null : self::cacheGet('controllers:v4');
            if (is_array($cached)) {
                return $controllers = $cached;
            }

            $root = __DIR__;
            $ignored = array_map('strtolower', array_merge(self::ALWAYS_IGNORED, ['auth'], CONFIG['ignore']));
            $found = [];
            $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                function (\SplFileInfo $file) {
                    return self::walkable($file);
                }
            ));
            $files = 0;
            foreach ($iterator as $file) {
                if (strtolower($file->getExtension()) !== 'php' || $file->getRealPath() === __FILE__ || ++$files > 5000) {
                    continue;
                }
                $relative = str_replace('\\', '/', substr($file->getRealPath(), strlen($root) + 1));
                $folder = self::controllerFolder($relative);
                $inDir = (bool) array_intersect(array_map('strtolower', explode('/', dirname($relative))), self::CONTROLLER_DIRS);
                $named = (bool) preg_match('/(controller|controlador)$/i', $file->getBasename('.php'));
                if (! $inDir && ! $named) {
                    continue;
                }

                // Inicio de sesión, registro, contraseñas: nunca son módulos (carpeta auth/ o los de Laravel).
                $inAuth = in_array('auth', array_map('strtolower', explode('/', dirname($relative))), true);
                foreach (self::classesIn($file->getRealPath()) as $class => $info) {
                    if ($inAuth || in_array($class, self::FRAMEWORK_CONTROLLERS, true)) {
                        continue;
                    }
                    // En un Laravel, los ajustes de la cuenta del starter kit (Settings/ProfileController...).
                    if (self::isLaravel() && in_array($class, ['ProfileController', 'PasswordController', 'SecurityController',
                        'AppearanceController', 'TwoFactorAuthenticationController', 'SessionsController', 'DeleteUserController'], true)
                        && (in_array('settings', array_map('strtolower', explode('/', dirname($relative))), true)
                            || $relative === 'app/Http/Controllers/ProfileController.php')) {
                        continue;
                    }
                    $base = preg_replace('/^(controller|controlador)_?|_?(controller|controlador)$/i', '', $class);
                    if ($info['abstract'] || $base === '' || strtolower($base) === 'base'
                        || (! $inDir && ! preg_match('/(controller|controlador)/i', $class))) {
                        continue; // la clase base de la que heredan los demás
                    }
                    $words = self::nameWords($base);
                    if (! $words || in_array($words[0], $ignored, true) || in_array(implode('-', $words), $ignored, true)) {
                        continue;
                    }
                    $key = implode('-', array_merge($folder ?? [], ['_'], $words));
                    $found[$key] = [
                        'class' => $class,
                        'file' => $relative,
                        'folder' => $folder,
                        'words' => $words,
                        'label' => ucfirst(implode(' ', $words)),
                        'aliases' => array_values(array_unique([self::compact($class), self::compact($base)])),
                        'methods' => array_values(array_unique(array_merge($found[$key]['methods'] ?? [], $info['methods']))),
                    ];
                }
            }
            ksort($found);
            $controllers = array_values($found);
            self::cachePut('controllers:v4', $controllers, 3600);

            return $controllers;
        }

        /**
         * Carpeta del controller que hace de módulo con 'carpeta': la primera que no solo
         * agrupa (src, app, modulos... ni controllers/). Sin ella, null.
         *   modulos/ventas/controllers/FacturaController.php -> ['ventas']
         *   app/controllers/ClientesController.php           -> null
         */
        private static function controllerFolder(string $relative): ?array
        {
            $skip = array_map('strtolower', array_merge(self::GROUP_DIRS, self::CONTROLLER_DIRS, CONFIG['group_dirs'] ?? []));
            foreach (array_slice(explode('/', $relative), 0, -1) as $dir) {
                $words = self::words($dir);
                if ($words && ! in_array(strtolower($dir), $skip, true) && ! preg_match('/^v\d+$/', strtolower($dir))) {
                    return $words;
                }
            }

            return null;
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
            $session = self::rawSession();

            // Lo de arriba manda; luego lo que está dentro de $_SESSION['usuario'], ['user']...
            // (hasta dos niveles: $_SESSION['auth']['user']['rol']).
            $flat = [];
            $add = function ($data, int $depth) use (&$add, &$flat) {
                if (is_object($data)) {
                    $data = get_object_vars($data);
                }
                if (! is_array($data)) {
                    return;
                }
                foreach ($data as $key => $value) {
                    if (is_string($key) && ! array_key_exists($key, $flat)) {
                        $flat[$key] = $value;
                    }
                }
                if ($depth >= 2) {
                    return;
                }
                foreach ($data as $key => $value) {
                    if (is_string($key) && (is_array($value) || is_object($value)) && self::isUserContainer($key)) {
                        $add($value, $depth + 1);
                    }
                }
            };
            $add($session, 0);

            return $flat;
        }

        /** ¿Guarda esta clave de la sesión los datos del usuario? usuario, user, datosUsuario... */
        private static function isUserContainer(string $key): bool
        {
            $key = strtolower($key);

            return in_array($key, self::USER_CONTAINERS, true) || strpos($key, 'usuario') !== false || strpos($key, 'user') !== false;
        }

        /** ¿Se recorre esta carpeta al buscar páginas, controllers o el menú? */
        private static function walkable(\SplFileInfo $file): bool
        {
            $name = $file->getFilename();
            if ($name[0] === '.') {
                return false;
            }
            if (! $file->isDir()) {
                return true;
            }
            if (in_array(strtolower($name), self::SKIP_DIRS, true)) {
                return false;
            }
            // En un Laravel solo cuenta app/ (lo demás es del framework: config, database, routes...).
            if (self::isLaravel()) {
                $relative = str_replace('\\', '/', substr((string) $file->getRealPath(), strlen(__DIR__) + 1));

                return $relative === 'app' || strpos($relative, 'app/') === 0;
            }

            return true;
        }

        /** ¿flags.php está en un proyecto Laravel? (Para Laravel está el paquete flags-client.) */
        private static function isLaravel(): bool
        {
            static $laravel = null;

            return $laravel ??= is_file(__DIR__.'/artisan') && is_dir(__DIR__.'/vendor/laravel/framework');
        }

        private static function rawSession(): array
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
                if (isset($session[$key]) && is_string($session[$key]) && strpos($session[$key], '@') !== false) {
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

            // Puesta a mano: 'rol' o, dentro de otra clave, 'usuario.rol'.
            if (CONFIG['role'] !== null) {
                $value = $session;
                foreach (explode('.', CONFIG['role']) as $part) {
                    $value = self::fields($value)[$part] ?? null;
                }

                $last = substr((string) strrchr('.'.CONFIG['role'], '.'), 1);

                return in_array(strtolower($last), array_map('strtolower', self::ADMIN_KEYS), true) && self::isYesNo($value)
                    ? self::adminRole($last, $value) : self::roleValue($value);
            }

            // La clave que usa el código del sistema (búsqueda diaria o php flags.php roles), luego las habituales.
            $learned = self::cacheGet('role-key');
            $keys = is_string($learned) ? array_merge([$learned], self::ROLE_KEYS) : self::ROLE_KEYS;

            // Arriba en la sesión y dentro de los datos del usuario ($_SESSION['usuario']['rol']).
            $places = [$session];
            foreach ($session as $key => $value) {
                $fields = self::fields($value);
                if ($fields && (in_array(strtolower((string) $key), array_map('strtolower', self::USER_SESSION_KEYS), true)
                    || array_intersect(['id', 'id_usuario', 'user_id', 'usuario_id', 'email', 'correo', 'username', 'login'], array_keys($fields)))) {
                    $places[] = $fields;
                }
            }

            foreach ($places as $place) {
                foreach ($keys as $key) {
                    if (($role = self::roleValue($place[$key] ?? null)) !== null) {
                        return $role;
                    }
                }
            }

            // Solo un sí/no de administrador: roles "admin" y "usuario".
            foreach ($places as $place) {
                foreach (self::ADMIN_KEYS as $key) {
                    if (array_key_exists($key, $place) && self::isYesNo($place[$key])) {
                        $admin = self::adminRole($key, true);
                        self::remember('roles', $admin, ['value' => $admin, 'label' => 'Administrador']);
                        self::remember('roles', 'usuario', ['value' => 'usuario', 'label' => 'Usuario']);

                        return self::adminRole($key, $place[$key]);
                    }
                }
            }

            return null;
        }

        /** Texto del rol: ['id' => 1, 'nombre' => 'Admin'] -> "Admin"; un objeto igual; null si no hay. */
        private static function roleValue($role): ?string
        {
            if (is_object($role)) {
                $role = self::fields($role);
            }
            if (is_array($role)) {
                $role = $role['nombre'] ?? $role['name'] ?? $role['rol'] ?? $role['descripcion'] ?? $role['id'] ?? null;
            }

            return is_scalar($role) && $role !== '' && ! is_bool($role) ? substr((string) $role, 0, 50) : null;
        }

        /** Campos de un array u objeto de la sesión (los públicos del objeto), o []. */
        private static function fields($value): array
        {
            if (is_array($value)) {
                return $value;
            }

            return is_object($value) ? get_object_vars($value) : [];
        }

        private static function isYesNo($value): bool
        {
            return is_bool($value) || in_array(is_string($value) ? strtolower($value) : $value,
                [0, 1, '0', '1', 's', 'n', 'si', 'sí', 'no', 'y', 'yes', 't', 'f', 'true', 'false'], true);
        }

        /** is_admin = sí -> "admin", es_superusuario = sí -> "superusuario"; no -> "usuario". */
        private static function adminRole(string $key, $value): string
        {
            $yes = $value === true || in_array(is_string($value) ? strtolower($value) : $value, [1, '1', 's', 'si', 'sí', 'y', 'yes', 't', 'true'], true);
            $name = preg_replace('/^(is|es)_?/', '', strtolower($key));

            return $yes ? ($name !== '' ? $name : 'admin') : 'usuario';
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

    // ----- MenuParser: copia de flags-client/src/MenuParser.php -----

    /**
     * Lee el menú de un sistema en sus plantillas (Blade, o PHP con HTML) sin ejecutarlas:
     * cada enlace del menú con los títulos de los grupos que lo contienen.
     *
     *   <li class="nav-header">VENTAS</li>                       [
     *   <li><a href="#">Facturación</a>                             ['labels' => ['Ventas', 'Facturación › Facturas'],
     *     <ul><li><a href="{{ route('facturas.index') }}">           'href' => "{{ route('facturas.index') }}"],
     *       Facturas</a></li></ul></li>                           ]
     *
     * Entiende las formas habituales: listas anidadas (AdminLTE, treeview), desplegables
     * (dropdown-menu), bloques plegables (collapse) y títulos de sección (nav-header,
     * dropdown-header, h6). Como mucho dos niveles: el grupo de fuera y el enlace (los
     * grupos intermedios van en el nombre del enlace).
     *
     * Copia de flags-client/src/MenuParser.php (el paquete de Laravel): si se cambia allí, hay
     * que cambiarla aquí igual (los tests de la tienda comparan las dos).
     */
    final class MenuParser
    {
        /** Pistas de que un elemento (o el archivo) es un menú. */
        private const MENU_HINT = '/menu|sidebar|side-?nav|navbar|nav-?bar|navigation|navegacion|treeview|dropdown|barra|lateral/i';

        /** Pistas de que un elemento contiene un submenú. */
        private const CONTAINER_HINT = '/(^|\s)(collapse|dropdown-menu|submenu|sub-menu|nav-treeview|treeview-menu|menu-sub|nav-second-level|nav-third-level|children|hijos|submenu-\w+)(\s|$)/i';

        /** El logo o nombre del sistema arriba del menú: no es una opción del menú. */
        private const BRAND_HINT = '/brand|logo/i';

        /** Lo que no es parte del nombre: contadores, iconos, flechas, textos para lectores de pantalla. */
        private const SKIP_HINT = '/badge|sr-only|visually-hidden|caret|arrow|tooltip|count|contador/i';

        /**
         * Enlaces del menú de una plantilla, en el orden del archivo.
         *
         * @param  bool  $wholeFile  el archivo entero es un menú (se llama menu.php, sidebar.blade.php...)
         * @return list<array{labels: list<string>, href: string}>
         */
        public static function parse(string $source, bool $wholeFile = false): array
        {
            if (stripos($source, '<a') === false || ! class_exists(\DOMDocument::class) || ! function_exists('mb_strlen')) {
                return [];
            }

            $codes = [];
            $html = self::protectCode($source, $codes);

            $dom = new \DOMDocument;
            $previous = libxml_use_internal_errors(true);
            $dom->loadHTML('<meta http-equiv="Content-Type" content="text/html; charset=utf-8"><div id="__flags_root">'.$html.'</div>');
            libxml_clear_errors();
            libxml_use_internal_errors($previous);

            $links = [];
            foreach ((new \DOMXPath($dom))->query('//a[@href]') ?: [] as $a) {
                if (! $a instanceof \DOMElement) {
                    continue;
                }
                $href = trim(self::restore($a->getAttribute('href'), $codes, true));
                if (! self::isLink($href) || (! $wholeFile && ! self::insideMenu($a)) || self::isBrand($a)) {
                    continue;
                }
                $label = self::label($a, $codes);
                if ($label === '') {
                    continue;
                }
                $links[] = ['labels' => [...self::groups($a, $codes), $label], 'href' => $href];
            }

            return self::tidy($links);
        }

        /**
         * El código (PHP, Blade) se cambia por marcas __FX0__ que se recuperan después: así el
         * HTML se puede leer sin ejecutar nada. Del PHP se conserva el HTML de sus cadenas
         * (echo '<li><a href="ventas.php">Ventas</a></li>') y las directivas de Blade
         * (@if, @can, @flag...) se quitan.
         *
         * @param  list<string>  $codes
         */
        private static function protectCode(string $source, array &$codes): string
        {
            $mark = function (string $code) use (&$codes): string {
                $codes[] = $code;

                return '__FX'.(count($codes) - 1).'__';
            };

            $source = preg_replace('/\{\{--.*?--\}\}/s', '', $source) ?? $source;
            $source = self::bladeComponents($source);

            // PHP: el HTML de sus cadenas, o una marca.
            $source = preg_replace_callback('/<\?(?:php\b|=)?(.*?)(?:\?>|\z)/s', function (array $m) use ($mark) {
                $html = '';
                if (preg_match_all('/\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)"/s', $m[1], $strings, PREG_SET_ORDER)) {
                    foreach ($strings as $string) {
                        $text = stripslashes($string[2] ?? '') ?: stripslashes($string[1]);
                        if (strpbrk($text, '<>') !== false) {
                            $html .= $text;
                        }
                    }
                }

                return $html !== '' ? $html : $mark($m[0]);
            }, $source) ?? $source;

            $source = preg_replace_callback('/\{!!.*?!!\}|\{\{.*?\}\}/s', function (array $m) use ($mark) {
                return $mark($m[0]);
            }, $source) ?? $source;

            // Directivas de Blade, con sus paréntesis: @if(...), @class([...]), @endif...
            return preg_replace('/(?<![\w@.])@[a-zA-Z]+(\s*\((?:[^()]++|(?1))*\))?/', '', $source) ?? $source;
        }

        /**
         * Componentes de Blade convertidos en el HTML que entienden las demás reglas:
         *   <x-nav-link :href="route('x')">Ventas</x-nav-link>   ->  <a href="{{ route('x') }}">Ventas</a>
         *   <x-slot name="trigger">Ventas</x-slot>               ->  <span>Ventas</span>   (título del desplegable)
         *   <x-slot name="content">...enlaces...</x-slot>        ->  <div class="dropdown-menu">...</div>
         * También la forma corta <x-slot:trigger>.
         */
        private static function bladeComponents(string $source): string
        {
            if (stripos($source, '<x-') === false) {
                return $source;
            }

            // Atributos con comillas: dentro puede haber "->" (request()->routeIs(...)).
            $attributes = '((?:\s+[^\s=>\/]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+))?)*)';

            // :href="route('x')" -> href="{{ route('x') }}"
            $source = preg_replace_callback('/<x-[\w.:-]+'.$attributes.'\s*\/?>/s', function (array $m) {
                return preg_replace(
                    '/(\s):href\s*=\s*("([^"]*)"|\'([^\']*)\')/',
                    '$1href="{{ $3$4 }}"',
                    $m[0]
                ) ?? $m[0];
            }, $source) ?? $source;

            // Componentes con href: son enlaces.
            $links = [];
            $source = preg_replace_callback('/<x-([\w.:-]+)'.$attributes.'\s*>/s', function (array $m) use (&$links) {
                if (strpos($m[1], 'slot') === 0 || ! preg_match('/\shref\s*=/', $m[2])) {
                    return $m[0];
                }
                $links[$m[1]] = true;

                return '<a'.$m[2].'>';
            }, $source) ?? $source;
            foreach (array_keys($links) as $name) {
                $source = (string) preg_replace('/<\/x-'.preg_quote($name, '/').'\s*>/', '</a>', $source);
            }

            // Ranuras: la de los enlaces es el submenú; las demás (trigger, icon...), texto.
            $stack = [];

            return preg_replace_callback('/<x-slot(?::([\w-]+))?'.$attributes.'\s*>|<\/x-slot(?::[\w-]+)?\s*>/', function (array $m) use (&$stack) {
                if (strpos($m[0], '</') === 0) {
                    return '</'.(array_pop($stack) ?? 'span').'>';
                }
                $name = $m[1] ?? '';
                if ($name === '' && preg_match('/\bname\s*=\s*["\']?([\w-]+)/', $m[2] ?? '', $found)) {
                    $name = $found[1];
                }
                if (preg_match('/content|menu|items|links|list|body/i', $name)) {
                    $stack[] = 'div';

                    return '<div class="dropdown-menu">';
                }
                $stack[] = 'span';

                return '<span>';
            }, $source) ?? $source;
        }

        /**
         * Devuelve el código a su sitio. En los nombres ($asCode = false) solo queda el texto
         * de las traducciones: {{ __('Ventas') }} -> "Ventas"; el resto del código se quita.
         *
         * @param  list<string>  $codes
         */
        private static function restore(string $text, array $codes, bool $asCode = false): string
        {
            return preg_replace_callback('/__FX(\d+)__/', function (array $m) use ($codes, $asCode) {
                $code = $codes[(int) $m[1]] ?? '';
                if ($asCode) {
                    return $code;
                }
                if (preg_match('/(?:\b__|\btrans|\blang|\b_e|\bgettext|\b_)\(\s*[\'"]([^\'"]+)[\'"]/', $code, $t)) {
                    // 'menu.ventas' -> "ventas"
                    return strpos($t[1], ' ') !== false ? $t[1] : ucfirst(str_replace(['_', '-'], ' ', (string) substr((string) strrchr('.'.$t[1], '.'), 1)));
                }

                return ' ';
            }, $text) ?? $text;
        }

        private static function isLink(string $href): bool
        {
            return $href !== '' && ! preg_match('/^(#|javascript:|mailto:|tel:|data:)/i', $href);
        }

        /** ¿Está en un menú? Un <nav>, <aside>, role="navigation" o algo con class/id de menú. */
        private static function insideMenu(\DOMElement $element): bool
        {
            for ($node = $element; $node instanceof \DOMElement; $node = $node->parentNode) {
                if (in_array(strtolower($node->tagName), ['nav', 'aside'], true) || $node->getAttribute('role') === 'navigation'
                    || preg_match(self::MENU_HINT, $node->getAttribute('class').' '.$node->getAttribute('id'))) {
                    return true;
                }
            }

            return false;
        }

        /** Nombre del enlace: su texto sin iconos ni contadores, o su title. */
        private static function label(\DOMElement $a, array $codes): string
        {
            $text = self::clean(self::restore(self::text($a), $codes));

            return $text !== '' ? $text : self::clean($a->getAttribute('title') ?: $a->getAttribute('aria-label'));
        }

        /**
         * Títulos de los grupos que contienen el enlace, de fuera hacia dentro: el título de
         * cada submenú (lo que va justo antes de la lista: <a href="#">Ventas</a><ul>...) y los
         * títulos de sección que van antes (<li class="nav-header">VENTAS</li>).
         *
         * @return list<string>
         */
        private static function groups(\DOMElement $a, array $codes): array
        {
            $groups = [];
            for ($node = $a; $node instanceof \DOMElement && $node->getAttribute('id') !== '__flags_root'; $node = $node->parentNode) {
                $tag = strtolower($node->tagName);
                if ($tag === 'a' || $tag === 'li') {
                    $header = self::header($node, $codes);
                    if ($header !== '') {
                        array_unshift($groups, $header);
                    }
                }
                if ($node !== $a && self::isContainer($node)) {
                    $title = self::containerTitle($node, $codes);
                    if ($title !== '') {
                        array_unshift($groups, $title);
                    }
                }
            }

            return $groups;
        }

        /** Título de sección antes del elemento, entre sus hermanos: el primero sin enlaces y con texto. */
        private static function header(\DOMElement $element, array $codes): string
        {
            for ($node = $element->previousSibling; $node !== null; $node = $node->previousSibling) {
                if (! $node instanceof \DOMElement) {
                    continue;
                }
                if (self::hasLink($node, $codes) || self::isContainer($node)) {
                    continue;
                }
                $tag = strtolower($node->tagName);
                $isTitle = in_array($tag, ['li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'dt', 'strong', 'b'], true)
                    || preg_match('/header|title|heading|titulo|seccion|section|label|divider-text/i', $node->getAttribute('class'));
                if ($isTitle) {
                    $text = self::clean(self::restore(self::text($node), $codes));
                    if ($text !== '') {
                        return $text;
                    }
                }
            }

            return '';
        }

        /** Título de un submenú: lo que va justo antes de él (el botón que lo abre), sin enlace real. */
        private static function containerTitle(\DOMElement $container, array $codes): string
        {
            for ($node = $container->previousSibling; $node !== null; $node = $node->previousSibling) {
                if ($node instanceof \DOMText && trim($node->nodeValue ?? '') === '') {
                    continue;
                }
                if (! $node instanceof \DOMElement || self::hasLink($node, $codes)) {
                    return '';
                }

                return self::clean(self::restore(self::text($node), $codes));
            }

            return '';
        }

        private static function isContainer(\DOMElement $element): bool
        {
            $tag = strtolower($element->tagName);

            return in_array($tag, ['ul', 'ol', 'menu'], true)
                || (in_array($tag, ['div', 'section', 'nav'], true) && preg_match(self::CONTAINER_HINT, $element->getAttribute('class')))
                || ($tag === 'div' && self::isAlpineSubmenu($element));
        }

        /**
         * Submenú plegable de Alpine: <button>Ventas</button><div x-show="abierto" x-collapse>...
         * (x-collapse, o x-show justo después del botón que lo abre).
         */
        private static function isAlpineSubmenu(\DOMElement $element): bool
        {
            if ($element->hasAttribute('x-collapse')) {
                return true;
            }
            if (! $element->hasAttribute('x-show')) {
                return false;
            }
            for ($node = $element->previousSibling; $node !== null; $node = $node->previousSibling) {
                if ($node instanceof \DOMElement) {
                    return strtolower($node->tagName) === 'button';
                }
            }

            return false;
        }

        private static function isBrand(\DOMElement $a): bool
        {
            $parent = $a->parentNode;

            return (bool) preg_match(self::BRAND_HINT, $a->getAttribute('class').' '.$a->getAttribute('id')
                .($parent instanceof \DOMElement ? ' '.$parent->getAttribute('class') : ''));
        }

        /** ¿Tiene (o es) un enlace a otra página? Los href="#" que abren submenús no cuentan. */
        private static function hasLink(\DOMElement $element, array $codes): bool
        {
            $anchors = strtolower($element->tagName) === 'a' ? [$element] : iterator_to_array($element->getElementsByTagName('a'));
            foreach ($anchors as $anchor) {
                if ($anchor instanceof \DOMElement && self::isLink(trim(self::restore($anchor->getAttribute('href'), $codes, true)))) {
                    return true;
                }
            }

            return false;
        }

        /** Texto visible, sin iconos, contadores ni submenús. */
        private static function text(\DOMNode $node): string
        {
            if ($node instanceof \DOMText) {
                return $node->nodeValue ?? '';
            }
            if (! $node instanceof \DOMElement) {
                return '';
            }
            $tag = strtolower($node->tagName);
            if (in_array($tag, ['i', 'svg', 'img', 'script', 'style', 'ul', 'ol', 'select', 'input'], true)
                || preg_match(self::SKIP_HINT, $node->getAttribute('class')) || self::isContainer($node)) {
                return '';
            }
            $text = '';
            foreach ($node->childNodes as $child) {
                $text .= ' '.self::text($child);
            }

            return $text;
        }

        /** "  VENTAS : " -> "Ventas" */
        private static function clean(string $text): string
        {
            $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES, 'UTF-8')), " \t\n\r\0\x0B:»«•·>-|");
            if ($text === '' || ! preg_match('/\pL/u', $text) || mb_strlen($text) > 60) {
                return '';
            }
            // Todo en mayúsculas (títulos de sección): "VENTAS" -> "Ventas".
            if (mb_strlen($text) > 3 && $text === mb_strtoupper($text)) {
                $text = mb_strtoupper(mb_substr($text, 0, 1)).mb_strtolower(mb_substr($text, 1));
            }

            return $text;
        }

        /**
         * Sin repetidos seguidos ("Ventas › Ventas"), sin el título que llevan TODOS los enlaces
         * (el nombre del sistema encima del menú) y como mucho dos niveles.
         *
         * @param  list<array{labels: list<string>, href: string}>  $links
         * @return list<array{labels: list<string>, href: string}>
         */
        private static function tidy(array $links): array
        {
            foreach ($links as $i => $link) {
                $labels = [];
                foreach ($link['labels'] as $label) {
                    if ($labels === [] || mb_strtolower(end($labels)) !== mb_strtolower($label)) {
                        $labels[] = $label;
                    }
                }
                $links[$i]['labels'] = $labels;
            }

            $first = $links[0]['labels'][0] ?? null;
            if ($first !== null && count($links) >= 3
                && array_filter($links, function (array $link) use ($first) {
                    return count($link['labels']) < 2 || $link['labels'][0] !== $first;
                }) === []) {
                foreach ($links as $i => $link) {
                    array_shift($links[$i]['labels']);
                }
            }

            foreach ($links as $i => $link) {
                if (count($link['labels']) > 2) {
                    $links[$i]['labels'] = [$link['labels'][0], implode(' › ', array_slice($link['labels'], 1))];
                }
            }

            return $links;
        }
    }
    // ----- fin de MenuParser -----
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
