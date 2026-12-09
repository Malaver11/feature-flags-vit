# Guía rápida: instalar el portal y conectar un sistema

Pasos mínimos para poner en marcha el portal de feature flags y conectar un sistema (Laravel 11, 12 o 13,
o PHP sin framework). Al final, qué hacer si algo falla.

## 1. Instalar el portal

Requisitos: PHP 8.4+ (con las extensiones `intl`, `pdo_pgsql` y, si se puede, `zip`), Composer, Node.js y
PostgreSQL.

```bash
git clone git@github.com:Malaver11/feature-flags-vit.git
cd feature-flags-vit
composer install
npm install
cp .env.example .env          # poner la base de datos (DB_*) y APP_URL
php artisan key:generate
php artisan migrate --seed    # tablas + los ambientes Desarrollo, Pruebas y Producción
php artisan flags:admin       # crea el primer Admin (pide nombre, correo y contraseña)
npm run build
composer run dev              # http://localhost:8000
```

Al entrar por primera vez, el Admin tiene que activar la verificación en dos pasos. Para quitarla en una
máquina de pruebas: `FLAGS_REQUIRE_TWO_FACTOR=` en el `.env` y `php artisan config:clear`.

**Importante si el sistema está en otra máquina.** `composer run dev` solo escucha en la propia máquina. Para
que otra llegue al portal:

```bash
php artisan serve --host=0.0.0.0 --port=8000
```

y entrar al portal por la IP de la red (por ejemplo `http://192.168.1.20:8000`), no por `localhost`. Así el
zip de conexión lleva esa IP. También se puede fijar en el `.env` del portal:
`FLAGS_PUBLIC_URL=http://192.168.1.20:8000`.

## 2. Crear la aplicación y descargar el zip

1. En el portal: **Aplicaciones → Nueva aplicación**, elegir el ambiente (normalmente Desarrollo).
2. El portal muestra el token **una sola vez**. En esa misma ventana: **Descargar archivos de conexión**,
   eligiendo *Laravel* o *PHP sin framework* y cómo agrupar los módulos (*por URL* o *por páginas*, *por
   controller* o *por carpeta*, ver la sección 4). El archivo ya viene con esa opción puesta.
3. El zip trae un `INSTALAR.md` con los pasos exactos y la URL y el token ya puestos.

Si se cierra la ventana sin descargar, hay que generar un token nuevo para volver a bajar el zip.

## 3. Conectar el sistema

### Laravel 11, 12 o 13

Desde la raíz del sistema, con el zip descomprimido:

```bash
mkdir -p packages
cp -r /ruta/del/zip/flags-client packages/
composer config repositories.flags-client path packages/flags-client
composer require flags-portal/client:@dev
```

Copiar el contenido de `flags.env` (del zip) al `.env` del sistema y luego:

```bash
php artisan config:clear
php artisan flags:status      # debe decir "Conectada, pero pendiente de aprobación"
```

### PHP sin framework

Copiar `flags.php` en la raíz del sistema y cargarlo al principio del archivo que usan todas las páginas
(normalmente el de la conexión a la base de datos):

```php
require_once __DIR__ . '/flags.php';
```

Comprobar con `php flags.php`. Si el sistema no tiene un archivo común, el `INSTALAR.md` del zip explica
cómo cargarlo sin tocar el código (`auto_prepend_file`).

### Aprobar

Un Admin aprueba la aplicación en **Aplicaciones**. Hasta entonces el sistema funciona igual que antes.

## 4. Módulos: por URL o por controller

Al conectarse, el sistema envía solo sus módulos al portal, todos **encendidos**. Si se apaga uno, sus
páginas muestran "Función no disponible".

**Primero manda el menú del sistema.** Si el sistema tiene su menú en las vistas (Blade) o en sus
archivos PHP (`menu.php`, `header.php`, un `<nav>`…), en Feature Flags se ve **igual que su menú**:
cada sección es un módulo, cada opción un submódulo con el nombre que ve el usuario, y lo que hace esa
opción (funciones del controller o páginas del mismo módulo) va dentro.

| En el menú del sistema | En Feature Flags |
|---|---|
| sección *VENTAS* | Módulo *Ventas* |
| opción *Facturas* | Submódulo *Ventas › Facturas* |
| anular una factura (`FacturaController@anular`) | *Ventas › Facturas › Anular* |

Lo que no está en el menú se organiza con una de estas reglas. Los menús que se arman en el navegador
(Vue, React) o con datos de la base de datos no se pueden leer: entonces solo cuentan las reglas.

- **Por URL** (lo normal): `/ventas`, `/ventas/reportes` → módulo *Ventas* con el submódulo *Reportes*.
- **Solo por controller**: cada controller es un módulo y cada función, un submódulo. Las rutas o
  páginas sin controller **no se leen** ni se bloquean.

  | En el código | En el portal |
  |---|---|
  | `VentasController` | Módulo *Ventas* |
  | `VentasController@index` | Submódulo *Listado* |
  | `VentasController@anular` | Submódulo *Anular* |
  | `create` + `store`, `edit` + `update` | Un solo submódulo: *Alta* y *Edición* |

  - **Laravel:** `FLAGS_MODULES_BY=controller` en el `.env` del sistema y `php artisan config:clear`.
    Comprobar con `php artisan flags:status --modules`: debe decir *"solo por controller"* y listar los
    controllers. Si sigue saliendo *"por URL"*, la configuración está en caché (vuelve a
    `config:clear`). Sirve también con controllers de módulos (`Modules\Ventas\Http\Controllers\...`).
  - **PHP sin framework:** `'by' => 'controller'` en el `CONFIG` de `flags.php` y comprobar con
    `php flags.php`. El controller y la función de cada visita se averiguan solos, se llamen como se
    llamen los parámetros: por los valores de la URL, por el autoload o aprendiendo de las visitas
    anteriores (solo la primera visita de una forma nueva pasa sin comprobar). Para no depender de
    eso: `Flags::controller('Ventas', 'anular')` en el router del sistema.

  Se puede apagar una sola función (solo esa deja de funcionar) o el controller entero (se apagan
  todas).

- **Por carpeta y controller**: `FLAGS_MODULES_BY=carpeta` (Laravel) o `'by' => 'carpeta'` en el
  `CONFIG` de `flags.php`. La misma regla en los dos.
  Tres niveles: la carpeta es el módulo, cada controller un submódulo y cada función su propio flag.

  | En el código | En el portal |
  |---|---|
  | carpeta `ventas/` (Laravel: `Ventas\`) | Módulo *Ventas* |
  | `ventas/FacturaController.php` | Submódulo *Ventas › Factura* |
  | `FacturaController::anular` | *Ventas › Factura › Anular* |

  En Feature Flags se elige el módulo (la carpeta) y el submódulo (el controller): las funciones salen
  debajo de su controller. Apagar la carpeta apaga todo lo de dentro.

En **Feature Flags**, el botón **Encendidos y apagados** muestra el estado real de cada flag por ambiente.

## 5. Si algo falla

| Qué pasa | Por qué | Qué hacer |
|---|---|---|
| `composer require` dice que no puede resolver las dependencias | Laravel o PHP más viejos de lo soportado | El paquete pide Laravel 11+ y PHP 8.2+ |
| *"The url supplied for the path repository does not exist"* | La carpeta no quedó en `packages/flags-client` | Revisar la ruta del paso 3 |
| `flags:status`: no se puede conectar | El sistema no llega al portal | Comprobar `FLAGS_URL`: desde otra máquina no puede ser `localhost` (ver paso 1) |
| `flags:status`: 401, token inválido | Token mal copiado o reemplazado por otro | Generar un token nuevo y descargar otro zip |
| `flags:status`: ambiente distinto | El token es de un ambiente y el sistema tiene otro `APP_ENV` | Descomentar `FLAGS_ENVIRONMENT=` en el `.env` (viene en `flags.env`) |
| La descarga del zip da error | Falta la carpeta `flags-client` o permisos | El mensaje lo dice; detalle en `storage/logs/laravel.log` del portal |
| Los módulos no aparecen | Aún no se visitó ninguna página o falta aprobar | Visitar una página o ejecutar `flags:status`, y aprobar en el portal |
| Con modo controller sigue leyendo todo (URL, páginas) | La configuración está en caché o el modo no está puesto | `php artisan config:clear` y `flags:status --modules`; en PHP, `'by' => 'controller'` en `flags.php` |
| En el portal no salen los roles del sistema | No se encontró dónde guarda el rol | Laravel: `php artisan flags:roles` (busca la columna y deja elegir); PHP: `php flags.php roles` (los busca en el código). O escribirlos: `flags:roles Admin Cajero` |
| Una función apagada sigue funcionando (PHP sin framework) | No se reconoce el controller en la URL | Ajustar `controller_param` / `action_param`, o llamar a `Flags::controller()` en el router |

Si el portal está caído, los sistemas conectados siguen funcionando con sus valores por defecto.
