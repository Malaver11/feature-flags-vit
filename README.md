# Gestión de ambientes y feature flags (VIT)

Portal web para encender y apagar funciones (_feature flags_) de **varias aplicaciones** en tres ambientes:
**Desarrollo**, **Pruebas** y **Producción**. Cada sistema se conecta al portal con un token y, desde ese momento,
sus módulos y flags se controlan desde aquí sin tocar su código.

## Qué hace

- **Feature Flags:** se elige **proyecto → módulo → submódulo** y cada flag se enciende o se apaga en cada
  ambiente, para un porcentaje de usuarios, para ciertos roles o para usuarios concretos.
- **Módulos y submódulos detectados solos:** al conectarse, cada sistema informa de sus módulos (grupos de
  pantallas), sus submódulos y los flags que usa su código. Apagar un módulo muestra "Función no disponible" en
  sus pantallas y apaga también lo que tiene dentro; el resto del sistema sigue igual.
- **Encendido por pasos:** un flag solo se enciende en Pruebas si ya está encendido en Desarrollo, y en
  Producción si lo está en los dos. Apagar siempre se puede.
- **Aprobaciones:** en Producción, el Developer propone y el Release Manager (o el Admin) aprueba o rechaza.
- **Cambios programados:** encender o apagar a una hora concreta, con aviso previo a los usuarios del sistema.
- **Historial:** quién cambió qué, cuándo y por qué, con la opción de volver atrás.
- **Reporte de errores:** fallos del portal y llamadas rechazadas de los sistemas, registrados solos, y
  problemas que reporta cualquier usuario. Con alerta en el Dashboard y exportación a CSV o PDF.
- **Tablero Kanban, Dashboard, avisos por correo, verificación en dos pasos y copias de seguridad.**

### Roles

| Rol             | Puede                                                       |
| --------------- | ----------------------------------------------------------- |
| Admin           | Todo                                                        |
| Developer       | Cambiar en Desarrollo y Pruebas; en Producción solo propone |
| Release Manager | Aprobar los cambios de Producción                           |
| Viewer          | Solo mirar (y reportar problemas)                           |

## Tecnología

Laravel 13 · Inertia 3 · Vue 3 · Tailwind 4 · PostgreSQL.

Los sistemas se conectan con el paquete `flags-portal/client` (Laravel 12 o 13) o con un solo archivo
`flags.php` (PHP 8.3+ sin framework). Los dos están en [`flags-client/`](flags-client/) y el portal los entrega
ya configurados en el zip de conexión de cada aplicación.

## Instalar

Requisitos: PHP 8.3+ (con `intl`), Composer, Node.js y PostgreSQL.

```bash
composer install && npm install
cp .env.example .env && php artisan key:generate
# Poner en .env la base de datos (DB_*), APP_URL y el correo (MAIL_*)
php artisan migrate --seed     # tablas y los tres ambientes
php artisan flags:admin        # el primer Admin (pide nombre, correo y contraseña)
npm run build
```

El portal arranca vacío. Con el Admin: **Usuarios** para dar de alta al equipo y **Aplicaciones** para conectar
cada sistema. En local, `composer run dev` lo sirve en http://localhost:8000 con el programador de tareas; en un
servidor hace falta un cron con `php artisan schedule:run` cada minuto.

Todo el detalle está en [GUIA.md](GUIA.md).

## Estructura

| Carpeta                        | Qué hay                                                                    |
| ------------------------------ | -------------------------------------------------------------------------- |
| `app/`, `routes/`, `database/` | El portal (Laravel)                                                        |
| `resources/js/pages/`          | Las pantallas (Vue + Inertia)                                              |
| `flags-client/`                | Paquete cliente para los sistemas conectados (Laravel y PHP sin framework) |
| `tests/`                       | Tests del portal                                                           |

## Calidad

```bash
php artisan test                               # usan PostgreSQL (base feature_flags_test) y sus datos de ejemplo
composer run lint                              # Pint
composer run types:check -- --memory-limit=1G  # PHPStan
```

## Pendiente

- Despliegue en un servidor real (HTTPS, cron, correo, colas).
- Copias de seguridad fuera de la máquina.
