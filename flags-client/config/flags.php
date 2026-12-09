<?php

/**
 * Cliente del portal de feature flags.
 *
 * Lo único obligatorio es FLAGS_URL y FLAGS_TOKEN en el .env. El token lo genera
 * el portal (Aplicaciones → Nueva aplicación) y la aplicación recibe sus flags
 * cuando un Admin la aprueba. Mientras tanto se usan los valores por defecto.
 *
 * Para cambiar algo de aquí:  php artisan vendor:publish --tag=flags-config
 */
return [

    // Dirección del portal, por ejemplo http://flags.miempresa.local
    'url' => env('FLAGS_URL'),

    // Token de esta aplicación (se ve una sola vez al crearla en el portal).
    'token' => env('FLAGS_TOKEN'),

    // Ambiente del portal que se consulta: development, staging o production.
    // Si no se indica, se deduce de APP_ENV (local → development).
    'environment' => env('FLAGS_ENVIRONMENT'),

    // Segundos que se guarda la respuesta del portal.
    'cache_ttl' => (int) env('FLAGS_CACHE_TTL', 30),

    // Segundos máximos de espera al portal antes de darlo por caído.
    'timeout' => (int) env('FLAGS_TIMEOUT', 2),

    // OPCIONAL. Atributo del usuario que guarda su rol ("role", "perfil", "tipo"...).
    // Con él, en el portal se puede encender un flag solo para ciertos roles.
    // null = se busca solo (Spatie, columna role/perfil/rol_id...). Si no lo encuentra:
    // php artisan flags:roles (busca la columna en la base de datos y deja elegirla). Para algo más complejo:
    //   Flags::resolveRoleUsing(function ($user) { return $user->perfil->codigo; });
    'role' => env('FLAGS_ROLE_ATTRIBUTE'),

    // OPCIONAL. Atributos del usuario con su email y su nombre. Se envían al portal para
    // que en un flag se pueda elegir a usuarios concretos (beta testers) con un buscador:
    // el portal anota a cada usuario que consulta (nombre, email y rol). Vacío = no se envía.
    'email' => env('FLAGS_EMAIL_ATTRIBUTE', 'email'),
    'name' => env('FLAGS_NAME_ATTRIBUTE', 'name'),

    // OPCIONAL. Nombres legibles de los roles: ['admin' => 'Administrador'].
    // Los roles que no estén aquí aparecen igual en el portal, con su valor tal cual.
    'roles' => [],

    // OPCIONAL. Flags con nombre, descripción y valor por defecto:
    //   'module-stock' => ['name' => 'Módulo Stock', 'description' => '...', 'default' => true],
    // No hace falta declararlos: cualquier Flags::enabled('x') que el portal no
    // conozca se le informa solo. "default" se usa si el portal no responde o la
    // aplicación aún no está aprobada.
    'flags' => [],

    // Módulos detectados solos a partir de las rutas del sistema, sin tocar su código:
    // todas las URL que empiezan igual forman un módulo.
    //   /productos, /productos/crear, /productos/5/editar  ->  flag "modulo-productos"
    // Se crean ENCENDIDOS: el sistema funciona igual que antes. Si en el portal se
    // apaga un módulo, sus URL muestran el aviso de "disabled" (abajo).
    'modules' => [
        'enabled' => env('FLAGS_MODULES', true),

        // De dónde salen los módulos:
        //   'url'        -> por la URL: /ventas, /ventas/reportes -> "modulo-ventas" › "reportes"
        //   'controller' -> SOLO los controllers: cada controller es un módulo y cada una de sus
        //                   funciones, un submódulo: VentasController@anular -> "modulo-ventas" ›
        //                   "modulo-ventas-anular". Así se puede apagar una sola función.
        //                   Las rutas sin controller del sistema (closures, Route::view, paquetes)
        //                   no son módulos y nunca se bloquean.
        //   'carpeta'    -> como 'controller', con la carpeta del controller delante: la carpeta es
        //                   el módulo, cada controller un submódulo y cada función su flag:
        //                   Ventas\FacturaController@anular -> "modulo-ventas" › "modulo-ventas-factura"
        //                   › "modulo-ventas-factura-anular". Las carpetas que solo agrupan (las de
        //                   'group_prefixes') no cuentan.
        //                   Con 'controller' y 'carpeta', create + store son un solo flag ("alta") y
        //                   edit + update otro ("edicion").
        //                   Ver lo detectado: php artisan flags:status --modules
        'by' => env('FLAGS_MODULES_BY', 'url'),

        // El MENÚ del sistema manda sobre 'by': se lee de las vistas Blade (sin ejecutarlas) y
        // cada opción agrupa el controller al que lleva, con los nombres que ve el usuario:
        //   sección "VENTAS" › opción "Facturas" (route('facturas.index'))  ->  FacturaController
        //   -> "modulo-ventas" › "modulo-ventas-facturas" › "modulo-ventas-facturas-anular"
        // Lo que no está en el menú sigue la regla de 'by'. Un menú que se arma en el navegador
        // (Vue, React) no se puede leer: entonces solo cuenta 'by'. false = no leer el menú.
        'menu' => (bool) env('FLAGS_MODULES_MENU', true),

        // Carpetas donde buscar el menú. null = las vistas del sistema (config/view.php).
        'menu_views' => null,

        // Nunca quedan submódulos invertidos ("Reportes › Ventas" y "Ventas › Reportes"): cada par
        // de nombres tiene un solo orden. Manda el menú; si no lo ordena, la mayoría del código (nombre
        // de la ruta 2, URL y carpetas 1); si empatan, arriba el nombre que agrupa más cosas, y si no, el
        // alfabético. false = cada ruta como la deja su fuente (flags:status avisa de las inversiones).
        'majority' => (bool) env('FLAGS_MODULES_MAJORITY', true),

        // Prefijo de la key de cada módulo en el portal.
        'prefix' => 'modulo-',

        // Submódulos: el tramo siguiente de la URL es un módulo dentro del módulo.
        //   /reportes/stock, /reportes/stock/{fecha}  ->  "modulo-reportes-stock" (dentro de "modulo-reportes")
        //   /productos/{id}/imagenes                  ->  "modulo-productos-imagenes"
        // Si se apaga el módulo, se apagan también sus submódulos. Los parámetros ({id}),
        // las versiones (v1) y las acciones (create, listar, exportar...) no son
        // submódulos: ver RouteModules::ACTIONS. false = un solo nivel.
        'submodules' => env('FLAGS_SUBMODULES', true),

        // Con 'carpeta', son también las carpetas de controllers que solo agrupan (Admin\, Api\...).
        // URL que agrupan por el segundo tramo: /api/clientes -> "modulo-api-clientes",
        // /panel/usuarios -> "modulo-panel-usuarios" (y /api/v1/clientes -> "modulo-api-clientes").
        'group_prefixes' => ['api', 'admin', 'panel', 'dashboard', 'sistema', 'app', 'modulos', 'modules'],

        // Primeros tramos que no se tratan como módulo, por ejemplo ['home', 'ayuda'].
        // El inicio de sesión (login, logout, password...) y las herramientas internas
        // (telescope, horizon...) se ignoran siempre: ver RouteModules::ALWAYS_IGNORED.
        'ignore' => [],
    ],

    // Aviso al entrar en un módulo o ruta apagados en el portal (responde 503, el
    // código de "en mantenimiento"). Para usar el diseño propio del sistema, crear
    // la vista resources/views/flags/disabled.blade.php (recibe $title y $message).
    'disabled' => [
        'title' => env('FLAGS_DISABLED_TITLE', 'Función no disponible'),
        'message' => env('FLAGS_DISABLED_MESSAGE', 'Esta sección está desactivada por el momento, por mantenimiento o porque aún no está habilitada. Vuelve a intentarlo más tarde.'),
    ],

    // Cortes programados en el portal con "Avisar a los usuarios": antes del corte se
    // añade un banner al final de las páginas ("no estará disponible hoy de 9:00 a
    // 13:00") y "Función no disponible" dice cuándo vuelve. false = sin banner (para
    // mostrarlo con el diseño propio, usar Flags::upcoming()).
    'notices' => [
        'banner' => (bool) env('FLAGS_NOTICE_BANNER', true),
    ],

];
