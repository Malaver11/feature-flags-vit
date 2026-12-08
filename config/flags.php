<?php

/**
 * Configuración del portal de feature flags.
 *
 * Los tokens de las aplicaciones no van aquí: los genera el portal
 * (Aplicaciones → Nueva aplicación) y en la base solo se guarda su hash.
 */
return [

    // Cuánto tiempo (segundos) vive en caché la configuración de un ambiente.
    // Igual la borramos al cambiar un flag; esto es solo una red de seguridad.
    'cache_ttl' => (int) env('FLAGS_CACHE_TTL', 3600),

    // Carpeta del paquete cliente (flags-portal/client), que viene dentro de este repo
    // en flags-client/. El botón "Descargar archivos de conexión" la empaqueta en un zip
    // junto con las instrucciones y el token (o solo standalone/flags.php para PHP sin framework).
    'client_package_path' => env('FLAGS_CLIENT_PATH', base_path('flags-client')),

    // Dirección del portal que se pone en ese zip (FLAGS_URL de los sistemas). Vacío = APP_URL,
    // salvo que APP_URL sea localhost y al portal se entre por otra dirección (la IP de la red):
    // entonces se usa esa, porque "localhost" en la máquina del sistema no es el portal.
    'public_url' => env('FLAGS_PUBLIC_URL'),

    // Avisos por correo de los cambios en estos ambientes (un resumen por acción: un
    // cambio, uno masivo o una aprobación). Van a los Admin y Release Manager activos
    // (menos a quien hizo el cambio) y a los correos de FLAGS_NOTIFY_EMAILS, separados
    // por comas. Vacío = sin avisos.
    'notify' => [
        'environments' => array_filter(explode(',', (string) env('FLAGS_NOTIFY_ENVIRONMENTS', 'production'))),
        'emails' => array_filter(array_map('trim', explode(',', (string) env('FLAGS_NOTIFY_EMAILS', '')))),
    ],

    // Roles que deben tener activada la verificación en dos pasos: sin ella solo
    // pueden entrar a Ajustes → Seguridad para configurarla. Vacío = nadie.
    'require_two_factor' => array_filter(explode(',', (string) env('FLAGS_REQUIRE_TWO_FACTOR', 'admin'))),

    // Copias de seguridad de la base del portal (php artisan flags:backup, cada día a
    // la hora indicada con el scheduler). Se guardan comprimidas en storage/app/backups.
    'backup' => [
        'path' => env('FLAGS_BACKUP_PATH', storage_path('app/backups')),
        'keep_days' => (int) env('FLAGS_BACKUP_KEEP_DAYS', 14), // se borran las copias con más días que esto
        'at' => env('FLAGS_BACKUP_AT', '03:00'),
    ],

];
