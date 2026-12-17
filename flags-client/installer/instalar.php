<?php

/**
 * Instalador del cliente del portal de feature flags para sistemas Laravel.
 *
 * Viene en el zip de conexión junto a flags-client/ y flags.env. Se ejecuta desde la raíz
 * del sistema (la carpeta que tiene artisan y composer.json):
 *
 *     php /ruta/del/zip/instalar.php
 *
 * o indicando dónde está el sistema:
 *
 *     php /ruta/del/zip/instalar.php /ruta/del/sistema
 *
 * o con doble clic en instalar.bat (Windows) o instalar.sh (Linux), que vienen en el mismo
 * zip. Dónde está el sistema, en este orden:
 *   1. la carpeta indicada en el portal al descargar el zip (instalar.json), si existe;
 *   2. la carpeta desde la que se ejecuta, o subiendo de carpeta en carpeta desde el zip
 *      (el zip descomprimido DENTRO del sistema);
 *   3. si no, pide que se arrastre a la ventana la carpeta del sistema.
 * Con una ventana delante, siempre pide confirmación (carpeta, APP_NAME y la aplicación del
 * portal) antes de cambiar nada.
 *
 * Qué hace, en orden (si algo falla, se para y dice qué hacer):
 *   1. Comprueba que es un proyecto Laravel 9 a 13 con PHP 8.0.2 o más.
 *   2. Copia el paquete a packages/flags-client (si ya estaba, lo reemplaza).
 *   3. Añade las líneas de flags.env al .env sin borrar nada (guarda una copia del .env).
 *   4. Lo instala con Composer.
 *   5. Limpia la caché de configuración y muestra la conexión y los módulos detectados.
 *   6. Busca los roles de los usuarios (pregunta dónde están si hay dudas) y los envía al portal.
 *
 * Sin sintaxis moderna a propósito: en un PHP viejo tiene que poder decir que es viejo.
 */
$zip = __DIR__;

/** ¿Es la raíz de un proyecto Laravel? (tiene artisan y composer.json) */
function esLaravel($carpeta)
{
    return $carpeta !== '' && is_file($carpeta.DIRECTORY_SEPARATOR.'artisan')
        && is_file($carpeta.DIRECTORY_SEPARATOR.'composer.json');
}

/** La raíz de Laravel más cercana subiendo desde $carpeta (ella incluida), o null. */
function buscarHaciaArriba($carpeta)
{
    $carpeta = (string) realpath($carpeta);
    while ($carpeta !== '') {
        if (esLaravel($carpeta)) {
            return $carpeta;
        }
        $padre = dirname($carpeta);
        if ($padre === $carpeta) {
            return null;
        }
        $carpeta = $padre;
    }

    return null;
}

echo 'Instalador del portal de feature flags'.PHP_EOL;

$interactivoAlInicio = function_exists('stream_isatty') ? @stream_isatty(STDIN) : true;

/** Pregunta en la ventana y devuelve lo escrito, sin comillas (las pone al arrastrar). */
function preguntar($texto)
{
    echo $texto;

    return trim((string) fgets(STDIN), " \t\n\r\0\x0B\"'");
}

/** APP_NAME del .env del sistema, para la confirmación (null si no hay). */
function nombreDelSistema($carpeta)
{
    $env = (string) @file_get_contents($carpeta.DIRECTORY_SEPARATOR.'.env');

    return preg_match('/^APP_NAME=(.*)$/m', $env, $m) ? trim($m[1], " \t\r\"'") : null;
}

// Qué aplicación y ambiente trae el zip, y la carpeta del sistema si se indicó en el
// portal al descargarlo. Los zips antiguos no traen instalar.json.
$datos = json_decode((string) @file_get_contents($zip.DIRECTORY_SEPARATOR.'instalar.json'), true);
$datos = is_array($datos) ? $datos : [];

$target = null;
if (isset($argv[1])) {
    $target = $argv[1]; // indicada a mano: se usa tal cual
} else {
    // 1. La carpeta que se escribió en el portal, si de verdad tiene el sistema.
    if (! empty($datos['carpeta'])) {
        if (esLaravel((string) realpath($datos['carpeta']))) {
            $target = $datos['carpeta'];
        } else {
            echo PHP_EOL.'Aviso: en la carpeta indicada en el portal ('.$datos['carpeta'].') no hay un proyecto Laravel.'.PHP_EOL
                .'Busco el sistema junto al zip.'.PHP_EOL;
        }
    }
    // 2. La carpeta desde la que se ejecuta, y si no, subiendo desde el zip (doble clic).
    if ($target === null && esLaravel((string) realpath(getcwd())) && realpath(getcwd()) !== realpath($zip)) {
        $target = getcwd();
    }
    if ($target === null) {
        $target = buscarHaciaArriba(dirname($zip));
    }
    if ($target === null && realpath(getcwd()) !== realpath($zip)) {
        $target = buscarHaciaArriba(getcwd());
    }
    // 3. Que la arrastren a la ventana.
    if ($target === null && $interactivoAlInicio) {
        $escrita = preguntar(PHP_EOL.'No encuentro el sistema. Arrastra aquí la carpeta del sistema'.PHP_EOL
            .'(la que tiene artisan) o escribe su ruta, y pulsa Enter:'.PHP_EOL.'> ');
        $target = $escrita !== '' ? $escrita : null;
    }
}

// Confirmación antes de tocar nada (solo con una ventana delante: un despliegue no pregunta).
while ($interactivoAlInicio && $target !== null && esLaravel((string) realpath($target))) {
    $carpeta = (string) realpath($target);
    $nombre = nombreDelSistema($carpeta);
    echo PHP_EOL.'Encontré este sistema:'.PHP_EOL
        .'  Carpeta: '.$carpeta.PHP_EOL
        .'  Nombre:  '.($nombre !== null && $nombre !== '' ? $nombre : '(sin APP_NAME en su .env)').PHP_EOL;
    if (! empty($datos['aplicacion'])) {
        echo 'Se va a conectar como "'.$datos['aplicacion'].'"'
            .(! empty($datos['ambiente']) ? ' ('.$datos['ambiente'].')' : '').' en el portal.'.PHP_EOL;
    }
    $respuesta = strtolower(preguntar('¿Es correcto? [S/n] '));
    if ($respuesta === '' || $respuesta[0] === 's' || $respuesta[0] === 'y') {
        break;
    }
    $escrita = preguntar(PHP_EOL.'Arrastra aquí la carpeta del sistema correcto (o escribe su ruta) y pulsa Enter.'.PHP_EOL
        .'Para salir sin cambiar nada, pulsa Enter sin escribir nada:'.PHP_EOL.'> ');
    if ($escrita === '') {
        echo PHP_EOL.'Salgo sin cambiar nada.'.PHP_EOL;
        exit(1);
    }
    $target = $escrita;
}

$target = rtrim((string) realpath((string) $target), DIRECTORY_SEPARATOR);

function linea($texto = '')
{
    echo $texto.PHP_EOL;
}

function paso($numero, $texto)
{
    linea();
    linea("[{$numero}/6] {$texto}");
}

function fallo($texto)
{
    linea();
    linea('ERROR: '.$texto);
    linea('Cuando lo corrijas, vuelve a ejecutar el instalador: se puede repetir sin problema.');
    exit(1);
}

/** Como ejecutar(), pero además devuelve lo que escribió (para explicar un fallo). */
function ejecutarYLeer($comando, $carpeta, &$texto)
{
    $antes = getcwd();
    chdir($carpeta);
    $lineas = [];
    exec($comando.' 2>&1', $lineas, $codigo);
    chdir($antes);
    $texto = implode(PHP_EOL, $lineas);
    linea($texto);

    return $codigo;
}

function ejecutar($comando, $carpeta)
{
    $antes = getcwd();
    chdir($carpeta);
    passthru($comando, $codigo);
    chdir($antes);

    return $codigo;
}

function copiar($origen, $destino)
{
    if (is_dir($destino)) {
        borrar($destino);
    }
    mkdir($destino, 0775, true);
    $archivos = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($origen, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($archivos as $archivo) {
        $ruta = $destino.DIRECTORY_SEPARATOR.substr($archivo->getPathname(), strlen($origen) + 1);
        if ($archivo->isDir()) {
            if (! is_dir($ruta)) {
                mkdir($ruta, 0775, true);
            }
        } elseif (! copy($archivo->getPathname(), $ruta)) {
            fallo("No se pudo copiar {$archivo->getPathname()}: revisa los permisos de la carpeta del sistema.");
        }
    }
}

function borrar($carpeta)
{
    $archivos = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($carpeta, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($archivos as $archivo) {
        $archivo->isDir() ? rmdir($archivo->getPathname()) : unlink($archivo->getPathname());
    }
    rmdir($carpeta);
}

/** Composer: el del sistema (composer.phar en la raíz) o el instalado en la máquina. */
function composer($carpeta)
{
    if (is_file($carpeta.DIRECTORY_SEPARATOR.'composer.phar')) {
        return escapeshellarg(PHP_BINARY).' composer.phar';
    }
    $salida = [];
    exec('composer --version 2>&1', $salida, $codigo);

    return $codigo === 0 ? 'composer' : null;
}

linea('Sistema: '.($target !== '' ? $target : '(no existe la carpeta indicada)'));

// ---------------------------------------------------------------- 1. Comprobaciones
paso(1, 'Comprobando el sistema');

if (PHP_VERSION_ID < 80002) {
    fallo('PHP '.PHP_VERSION.' es muy antiguo: el paquete necesita PHP 8.0.2 o más (lo mínimo de Laravel 9).');
}
if (! is_dir($zip.DIRECTORY_SEPARATOR.'flags-client') || ! is_file($zip.DIRECTORY_SEPARATOR.'flags.env')) {
    fallo('Falta flags-client/ o flags.env junto a instalar.php. Descomprime el zip completo y ejecuta el instalador desde ahí.');
}
if ($target === '' || ! is_file($target.DIRECTORY_SEPARATOR.'artisan') || ! is_file($target.DIRECTORY_SEPARATOR.'composer.json')) {
    fallo('Esta carpeta no es la raíz de un proyecto Laravel (no tiene artisan y composer.json). '
        .'Descomprime el zip dentro de la carpeta del sistema y vuelve a darle doble clic a instalar, '
        .'o entra en la carpeta del sistema y ejecuta: php '.$zip.DIRECTORY_SEPARATOR.'instalar.php');
}
if (realpath($zip) === $target) {
    fallo('Estás ejecutándolo dentro de la carpeta del zip. Entra en la carpeta del sistema, o indícala: php instalar.php /ruta/del/sistema');
}

$version = null;
$lock = json_decode((string) @file_get_contents($target.DIRECTORY_SEPARATOR.'composer.lock'), true);
foreach (isset($lock['packages']) ? $lock['packages'] : [] as $paquete) {
    if ($paquete['name'] === 'laravel/framework') {
        $version = ltrim($paquete['version'], 'v');
    }
}
if ($version === null) {
    fallo('No se encuentra la versión de Laravel (falta composer.lock o no tiene laravel/framework). '
        .'Ejecuta antes "composer install" en el sistema.');
}
$mayor = (int) $version;
if ($mayor < 9) {
    fallo("El sistema usa Laravel {$version} y el paquete funciona con Laravel 9 a 13. "
        .'Para versiones anteriores, avisa a quien mantiene el portal.');
}
linea("  Laravel {$version}, PHP ".PHP_VERSION.': compatible.');

$composer = composer($target);
if ($composer === null) {
    fallo('No se encuentra Composer en esta máquina. Instálalo (https://getcomposer.org) '
        .'o copia composer.phar en la raíz del sistema, y vuelve a ejecutar el instalador.');
}
linea('  Composer encontrado.');

// ---------------------------------------------------------------- 2. Copiar el paquete
paso(2, 'Copiando el paquete a packages/flags-client');

$destino = $target.DIRECTORY_SEPARATOR.'packages'.DIRECTORY_SEPARATOR.'flags-client';
$yaEstaba = is_dir($destino);
copiar($zip.DIRECTORY_SEPARATOR.'flags-client', $destino);
linea($yaEstaba ? '  Ya estaba: se reemplazó por el de este zip.' : '  Copiado.');

// ---------------------------------------------------------------- 3. .env
paso(3, 'Añadiendo la configuración al .env');

$envPath = $target.DIRECTORY_SEPARATOR.'.env';
if (! is_file($envPath)) {
    fallo('El sistema no tiene archivo .env. Créalo (normalmente copiando .env.example) y vuelve a ejecutar el instalador.');
}
$env = (string) file_get_contents($envPath);
$copia = $envPath.'.antes-de-flags';
if (! is_file($copia)) {
    copy($envPath, $copia);
    linea('  Copia del .env original en .env.antes-de-flags');
}

$nuevas = [];
foreach (preg_split('/\R/', (string) file_get_contents($zip.DIRECTORY_SEPARATOR.'flags.env')) as $fila) {
    if (preg_match('/^\s*([A-Z0-9_]+)=(.*)$/', $fila, $m)) {
        $nuevas[$m[1]] = $fila;
    }
}
$anadidas = [];
foreach ($nuevas as $clave => $fila) {
    $patron = '/^'.preg_quote($clave, '/').'=.*$/m';
    if (preg_match($patron, $env)) {
        $env = preg_replace($patron, str_replace(['\\', '$'], ['\\\\', '\\$'], $fila), $env);
        linea("  {$clave}: actualizada");
    } else {
        $anadidas[] = $fila;
        linea("  {$clave}: añadida");
    }
}
if ($anadidas) {
    $env = rtrim($env).PHP_EOL.PHP_EOL.'# Portal de feature flags'.PHP_EOL.implode(PHP_EOL, $anadidas).PHP_EOL;
}
if (file_put_contents($envPath, $env) === false) {
    fallo('No se pudo escribir el .env: revisa los permisos.');
}

// ---------------------------------------------------------------- 4. Composer
paso(4, 'Instalando el paquete con Composer (puede tardar un poco)');

if (ejecutar($composer.' config repositories.flags-client path packages/flags-client', $target) !== 0) {
    fallo('Composer no pudo registrar la carpeta del paquete (mira el mensaje de arriba).');
}
$salida = '';
$instalado = function () use ($target) {
    return is_file($target.DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'flags-portal'.DIRECTORY_SEPARATOR.'client'.DIRECTORY_SEPARATOR.'composer.json')
        && strpos((string) file_get_contents($target.DIRECTORY_SEPARATOR.'composer.json'), 'flags-portal/client') !== false;
};
$codigo = ejecutarYLeer($composer.' require flags-portal/client:@dev --no-interaction', $target, $salida);
// Si Composer no pudo resolver, lo deshace todo ("Installation failed, reverting"): eso sí es un fallo.
$soloScript = $codigo !== 0 && stripos($salida, 'Installation failed') === false && stripos($salida, 'could not be resolved') === false;
if ($soloScript && $instalado()) {
    // El paquete se instaló, pero después falló un script propio del sistema (los de
    // "post-update-cmd" en su composer.json): no es del paquete, se sigue.
    linea('  Aviso: el paquete quedó instalado, pero después falló un script del propio sistema (mira el mensaje de arriba).');
    linea('  No es del paquete del portal: se sigue con la conexión.');
} elseif ($codigo !== 0 || ! $instalado()) {
    // Lo más común: a esta máquina le falta una extensión de PHP que pide OTRO paquete del
    // sistema (bcmath, gd, intl...). Composer lo revisa todo al instalar y se para.
    if (preg_match_all('/requires (?:PHP extension )?ext-([\w-]+)/i', $salida, $faltan)) {
        $extensiones = array_values(array_unique($faltan[1]));
        $lineas = implode(PHP_EOL, array_map(function ($e) {
            return '      extension='.$e;
        }, $extensiones));
        fallo('A esta máquina le falta la extensión de PHP '.implode(', ', $extensiones).'. No la pide el paquete del portal, '
            .'sino otro paquete que ya usa el sistema; Composer lo comprueba todo al instalar.'.PHP_EOL
            .'  Actívala en el php.ini (el comando "php --ini" dice cuál es) quitando el ";" de:'.PHP_EOL
            .$lineas.PHP_EOL
            .'  Si el sistema funciona en el navegador, puede que el PHP de la terminal use otro php.ini que el del servidor web.');
    }
    fallo('Composer no pudo instalar el paquete (mira el mensaje de arriba). Lo más común: '
        .'otra dependencia del sistema choca con la versión de Laravel, o falta una extensión de PHP.');
}

// ---------------------------------------------------------------- 5. Comprobar
paso(5, 'Comprobando la conexión con el portal');

$php = escapeshellarg(PHP_BINARY);
ejecutar($php.' artisan config:clear', $target);
$codigo = ejecutar($php.' artisan flags:status --modules', $target);

if ($codigo !== 0) {
    linea();
    linea('El paquete quedó instalado, pero la conexión con el portal falló (mira el mensaje de arriba).');
    linea('Corrige FLAGS_URL o FLAGS_TOKEN en el .env, comprueba con: php artisan flags:status');
    linea('y después envía los roles con: php artisan flags:roles');
    exit(1);
}

// ---------------------------------------------------------------- 6. Roles
paso(6, 'Leyendo los roles de los usuarios');

// Primero sin preguntar: si los roles se reconocen solos, se envían y no hay nada que elegir.
// Solo si no se encuentran, y hay una terminal delante, flags:roles pregunta dónde están
// (o deja escribirlos a mano). Sin terminal (un script, un despliegue) se queda en el aviso.
$salidaRoles = '';
$roles = ejecutarYLeer($php.' artisan flags:roles --no-interaction', $target, $salidaRoles);
$reconocidos = stripos($salidaRoles, 'No se encontró en la base de datos') === false
    && stripos($salidaRoles, 'se lee de: no se encontró') === false;
$interactivo = function_exists('stream_isatty') ? @stream_isatty(STDIN) : true;
if ($roles === 0 && $reconocidos) {
    linea('  Roles reconocidos solos y enviados al portal.');
} elseif ($interactivo) {
    linea();
    linea('  No se reconocieron los roles solos. Elige dónde guarda el sistema el rol de cada usuario');
    linea('  (escribe el número y Enter). Si el sistema no tiene roles, elige "Salir sin cambiar nada".');
    $roles = ejecutar($php.' artisan flags:roles', $target);
} else {
    linea('  No se reconocieron los roles solos: elígelos después con php artisan flags:roles');
}

linea();
if ($roles !== 0) {
    linea('La conexión funciona, pero los roles no se enviaron (mira el mensaje de arriba).');
    linea('Puedes repetirlo cuando quieras con: php artisan flags:roles');
}
linea('Listo. Si arriba dice "pendiente de aprobación", falta que un Admin la apruebe en el portal');
linea('(menú Aplicaciones); hasta entonces el sistema funciona igual que antes.');
exit(0);
