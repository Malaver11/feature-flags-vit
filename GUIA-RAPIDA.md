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
   eligiendo *Laravel* o *PHP sin framework*.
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

- **Por URL** (lo normal): `/ventas`, `/ventas/reportes` → módulo *Ventas* con el submódulo *Reportes*.
- **Por controller** (solo Laravel): añadir al `.env` del sistema

  ```
  FLAGS_MODULES_BY=controller
  ```

  y `php artisan config:clear`. Cada controller es un módulo y cada función, un submódulo:

  | En el código | En el portal |
  |---|---|
  | `VentasController` | Módulo *Ventas* |
  | `VentasController@index` | Submódulo *Listado* |
  | `VentasController@anular` | Submódulo *Anular* |

  Se puede apagar una sola función (solo esa ruta deja de funcionar) o el controller entero (se apagan
  todas). Las rutas sin controller propio se siguen agrupando por URL.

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

Si el portal está caído, los sistemas conectados siguen funcionando con sus valores por defecto.
