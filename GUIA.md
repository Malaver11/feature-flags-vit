# Guía del portal de feature flags

Cómo poner en marcha el portal, usarlo día a día y conectarle otros sistemas, Laravel o PHP sin framework.

- **Portal** (este repositorio): donde se encienden y apagan los flags. En local, http://localhost:8000
- **Paquete cliente** (carpeta [`flags-client/`](flags-client/) de este repositorio): se instala en cada sistema
  para conectarlo al portal. El portal lo empaqueta solo en el zip de conexión (sección 5).

---

## Índice

1. [Conceptos](#1-conceptos)
2. [Puesta en marcha](#2-puesta-en-marcha)
3. [Usuarios y permisos del portal](#3-usuarios-y-permisos-del-portal)
4. [Usar el portal](#4-usar-el-portal)
5. [Conectar un sistema](#5-conectar-un-sistema)
6. [Usar los flags en el código](#6-usar-los-flags-en-el-código)
7. [Roles del sistema conectado](#7-roles-del-sistema-conectado)
8. [Qué pasa si…](#8-qué-pasa-si)
9. [Referencia de la API](#9-referencia-de-la-api)
10. [Comandos útiles](#10-comandos-útiles)
11. [Solución de problemas](#11-solución-de-problemas)

---

## 1. Conceptos

| Concepto              | Qué es                                                                                                                                                                                                                        |
| --------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Aplicación**        | Un sistema conectado al portal (por ejemplo, un almacén). Tiene un nombre, una key única (`almacen`) y un token por ambiente.                                                                                                 |
| **Token**             | La credencial de una aplicación **para un ambiente**: como mucho uno de Desarrollo, uno de Pruebas y uno de Producción. Solo sirve para leer los flags de su ambiente. Se ve **una sola vez**; el portal solo guarda su hash. |
| **Flag**              | Un interruptor de una aplicación, por ejemplo `module-stock`. Cada flag pertenece a **una** aplicación.                                                                                                                       |
| **Ambiente**          | Desarrollo, Pruebas y Producción (en el portal). En la API y en los sistemas conectados se usan sus claves: `development`, `staging` y `production`. Cada flag tiene un estado distinto en cada uno.                          |
| **Estado**            | Para cada flag y ambiente: encendido o apagado, porcentaje de usuarios (0–100) y, opcionalmente, los roles que lo reciben.                                                                                                    |
| **Módulo**            | Un grupo de URL del sistema con el mismo inicio (`/productos/*`). El paquete los detecta solo al conectarse y los crea encendidos.                                                                                            |
| **Submódulo**         | Un módulo dentro de otro (`/reportes/stock` dentro de `/reportes`). Si el módulo está apagado, todo lo de dentro también.                                                                                                     |
| **Descubrimiento**    | El paquete informa solo al portal de los módulos del sistema y de cada flag o rol que ve en el código. No hay que declarar nada.                                                                                              |
| **Valor por defecto** | Lo que vale un flag mientras el portal no responde o la aplicación no está aprobada.                                                                                                                                          |

**Ciclo de vida de una aplicación:**

```
 Admin o Developer la crea ──► PENDIENTE ──(un Admin pulsa Aprobar)──► APROBADA
   (token de Desarrollo)          ▲                                       │
                                  └────────────(Desconectar)──────────────┘
```

- **Pendiente:** el sistema ya puede conectarse e informar sus flags (el Admin ve qué usa), pero no recibe
  su estado: usa sus valores por defecto.
- **Aprobada:** se crean sus flags y recibe su estado en cada consulta.

---

## 2. Puesta en marcha

### Requisitos

- PHP 8.3+ con la extensión `intl`, Composer y Node.js.
- PostgreSQL con una base para el portal (p. ej. `feature_flags`) y, para los tests, `feature_flags_test`.

### Instalar

```bash
composer install
npm install
cp .env.example .env              # y poner en él la base de datos (DB_*), APP_URL y el correo (MAIL_*)
php artisan key:generate
php artisan migrate --seed        # tablas + los tres ambientes (Desarrollo, Pruebas, Producción)
php artisan flags:admin           # crea el primer Admin: pide nombre, correo y contraseña
npm run build
```

El portal arranca **vacío**: sin aplicaciones, sin flags y con un solo usuario, el Admin. Al entrar por
primera vez le pide activar la verificación en dos pasos (ver [Seguridad](#seguridad-verificación-en-dos-pasos-y-copias-de-seguridad)).
Después:

1. **Usuarios** → crear al resto del equipo con su rol (sección 3).
2. **Aplicaciones** → conectar cada sistema (sección 5).

### Arrancar en local

```bash
composer run dev     # http://localhost:8000 (incluye el programador de tareas: schedule:work)
```

En un servidor hacen falta un cron con `php artisan schedule:run` cada minuto (cambios programados, copias
de seguridad, limpieza del reporte de errores) y el correo configurado.

---

## 3. Usuarios y permisos del portal

El primer Admin se crea al instalar (`php artisan flags:admin`); el resto, desde **Usuarios**.

| Acción                                               | Admin                       | Developer                                   | Release Manager      | Viewer               |
| ---------------------------------------------------- | --------------------------- | ------------------------------------------- | -------------------- | -------------------- |
| Ver flags, aplicaciones e historial                  | ✅                          | ✅                                          | ✅                   | ✅                   |
| Editar flags en development y staging                | ✅                          | ✅                                          | ❌                   | ❌                   |
| Editar flags en production                           | ✅                          | ❌                                          | ✅                   | ❌                   |
| Proponer cambios en production (otro los aprueba)    | —                           | ✅                                          | —                    | ❌                   |
| Aprobar o rechazar propuestas de production          | ✅                          | ❌                                          | ✅                   | ❌                   |
| Pasar flags de un ambiente a otro                    | al destino que pueda editar | a dev/staging; a production, como propuesta | a production         | ❌                   |
| Fecha de caducidad, archivar y restaurar flags       | ✅                          | ✅                                          | ❌                   | ❌                   |
| Eliminar flags archivados                            | ✅                          | ❌                                          | ❌                   | ❌                   |
| Crear aplicaciones (y ver su primer token)           | ✅                          | ✅ (token de dev o staging)                 | ❌                   | ❌                   |
| Aprobar o desconectar aplicaciones                   | ✅                          | ❌                                          | ❌                   | ❌                   |
| Generar el token de un ambiente que no tiene         | ✅                          | solo dev y staging                          | ❌                   | ❌                   |
| Reemplazar un token existente (**Nuevo**)            | ✅                          | ❌                                          | ❌                   | ❌                   |
| Eliminar aplicaciones                                | ✅                          | ❌                                          | ❌                   | ❌                   |
| Crear usuarios, cambiarles el rol, desactivarlos     | ✅                          | ❌                                          | ❌                   | ❌                   |
| Reportar un problema (Errores)                       | ✅                          | ✅                                          | ✅                   | ✅                   |
| Ver todo el reporte de errores y marcarlos resueltos | ✅                          | ✅                                          | solo los que reportó | solo los que reportó |

### Dar de alta a alguien

No hay registro público: el login no tiene "Regístrate" y `/register` no existe. Los usuarios los crea un Admin
en el menú **Usuarios** (solo lo ve el Admin):

1. **Nuevo usuario:** nombre, email y rol.
2. Le llega un correo con un enlace para elegir su contraseña. El portal también se lo muestra al Admin una sola
   vez, por si el correo no llega (en local, con `MAIL_MAILER=log`, el correo solo queda en
   `storage/logs/laravel.log`). El enlace sirve una vez y caduca en 60 minutos; **Reenviar enlace** genera otro.
3. Hasta que elige la contraseña aparece como **Sin contraseña aún**.

En la misma lista el Admin cambia el rol de cada uno y puede:

- **Desactivar:** se le cierra la sesión al momento y no puede volver a entrar; su historial se conserva.
  **Activar** lo deshace.
- **Eliminar:** solo si no tiene cambios en el historial (el historial no se puede tocar y apunta a él);
  si los tiene, hay que desactivarlo.

Nadie puede cambiarse el rol, desactivarse ni eliminarse a sí mismo desde aquí, así que siempre queda al menos
un Admin activo.

---

## 4. Usar el portal

### 4.1 Feature Flags

1. Menú **Feature Flags**. Al entrar no hay nada elegido: se llena el selector de arriba y entonces sale la tabla.
2. **Proyecto:** la aplicación aprobada.
   **Módulo:** _Todos los módulos_, uno concreto o _Flags sueltos_ (los que no están dentro de ningún módulo).
   **Submódulo:** solo si el módulo tiene submódulos: _El módulo y todos sus submódulos_, _Solo el módulo_ o
   uno concreto. Lo elegido queda en la dirección (`?app=…&module=…&sub=…`): al recargar no se pierde.
3. La tabla muestra cada flag con su estado en cada ambiente (los submódulos, sangrados bajo su módulo):
    - `ON · 25%` / `OFF`. (La versión de cada celda ya no se muestra: los cambios se ven en el Historial.)
    - "Apagado para Vendedor, …" si está limitado por rol (esos roles no lo reciben).
    - "Beto (Vendedor)" o "+3 usuarios" si tiene usuarios concretos (al pasar el ratón se ven todos).
    - "Fulano · 3:12" si otra persona lo está editando.
    - "Apagado por su módulo" en un submódulo encendido cuyo módulo está apagado: el sistema lo recibe apagado.
4. **Editar** (solo aparece si tu rol puede cambiar ese ambiente):
    - Al pulsarlo, el flag queda **reservado para ti 5 minutos**. Nadie más puede editarlo mientras tanto.
    - **Encendido:** activa o desactiva el flag.
    - **Porcentaje de usuarios:** a qué parte de los usuarios les llega (100 = a todos).
    - **Roles:** _Todos los roles_, _Solo estos roles_ (los marcados lo reciben) o _Apagar para estos roles_
      (los marcados dejan de verlo y los demás siguen igual). Al cambiar de opción se desmarcan los roles.
      También está en _Proponer cambio_.
    - **Usuarios concretos (opcional):** se eligen con un buscador por nombre, email o ID. Ver
      [Usuarios concretos](#usuarios-concretos-beta-testers).
      También está en _Proponer cambio_.
    - **Motivo del cambio:** obligatorio, queda en el historial.
    - **Guardar.** Si otra persona guardó antes o tu reserva venció, aparece un aviso: cerrar y volver a abrir.
5. Cancelar o cerrar el diálogo libera la reserva.
6. **Cambiar varios a la vez**, sin ir celda por celda:
    - **Un flag o módulo en todos los ambientes:** en su fila, _En todos los ambientes: Apagar / Encender_.
      El diálogo marca los ambientes donde cambiaría; los que tu rol no puede cambiar (o que otra persona
      está editando) aparecen sin poder marcarse, y los que ya estaban así se indican aparte.
    - **Todos los flags de un ambiente:** bajo el nombre del ambiente, _Todos: Apagar / Encender_ (por
      ejemplo, para poner todo producción en mantenimiento). El diálogo lista los flags que cambiarían, todos
      marcados: se puede desmarcar los que no se quieran tocar.
    - En los dos casos se pide motivo y queda una entrada de historial por cada flag y ambiente
      ("Cambio masivo: …"). Si entra producción, además hay que escribir su nombre para confirmar.
    - **Encender:** cada flag conserva su porcentaje, sus roles y su lista de usuarios; los que estaban al 0 %
      pasan al 100 %, salvo los que tienen usuarios concretos (siguen solo para ellos).
    - Al apagar módulos, sus pantallas muestran "Función no disponible" al momento.
7. **Descripción:** debajo de cada flag o módulo se ve qué hace. Admin y Developer pueden escribirla o
   cambiarla con **Escribir qué hace** / **Editar descripción** (es la misma en todos los ambientes y no
   pide motivo). Al lado aparece quién la escribió. Desde ese momento el sistema conectado ya no la cambia;
   si se deja vacía, vuelve a usarse la que informa el sistema.
8. **Último uso:** debajo de cada flag se ve cuándo lo consultó por última vez el código del sistema
   ("Último uso en el código: hace 2 horas"). Si lleva más de 30 días sin consultarse sale en ámbar con
   "sin uso, ¿se puede archivar?": probablemente es un resto que ya se puede quitar del código y
   [archivar](#ciclo-de-vida-caducidad-archivar-y-eliminar).
9. **Programar** (al lado de Editar): encender o apagar el flag en ese ambiente a una fecha y hora, con motivo.
    - Al encender se puede indicar el porcentaje; si no, conserva el que tenga (o pasa al 100 % si estaba al 0).
      Los roles no se tocan.
    - La hora se elige en la del navegador. Los pendientes se ven en la celda ("Se apaga 3 nov 2026, 8:00");
      la **X** lo cancela. Programar y cancelar piden el mismo permiso que editar ese ambiente.
    - Se aplica en el minuto siguiente, **a nombre y con el permiso de quien lo programó**: si para entonces
      ya no puede cambiar ese ambiente (otro rol, desactivado), no se aplica y queda como rechazado en el
      Historial. Si alguien está editando el flag en ese momento, espera a que termine.
    - **Hasta (opcional):** convierte el cambio en un horario. "Apagar de 9:00 a 13:00" crea dos cambios
      enlazados: a las 13:00 se vuelve a encender (con el porcentaje que tenga). La **X** en cualquiera de los
      dos cancela el horario entero.
    - **Avisar a los usuarios del sistema** (marcado por defecto al apagar): de 1 hora a 1 semana antes, los
      sistemas conectados muestran un aviso al pie de sus páginas, por ejemplo "«Módulo Pedidos» no estará
      disponible hoy de 9:00 a 13:00". El usuario lo puede cerrar. Durante el corte, "Función no disponible"
      añade "Vuelve a estar disponible hoy a las 13:00". Solo lo ven los usuarios a los que les llega el flag,
      con la hora de su navegador. En la celda, la campana 🔔 indica que lleva aviso. Ver
      [el aviso en el sistema conectado](#aviso-de-cortes-programados).
    - **También en grupo:** los diálogos **Todos: Apagar / Encender** (cabecera de un ambiente) y **En todos los
      ambientes** (fila de un flag) tienen **Ahora / Programar**, con los mismos campos (fecha, hasta y aviso). Se
      crea un cambio por celda; si se apagan varios módulos con el mismo horario, el sistema conectado los anuncia
      en un solo aviso ("«Pedidos» y «Clientes» no estarán disponibles…"). Al cancelar uno con la **X**, se puede
      cancelar todo el grupo o solo ese. Si tu rol no puede cambiar alguno de los ambientes, no se programa nada.
    - En el Historial sale con el motivo "Programado: …".
    - Necesita el scheduler: `composer run dev` lo arranca solo (`schedule:work`). En un servidor, un cron con
      `* * * * * php artisan schedule:run`. A mano: `php artisan flags:run-scheduled`.

**Cómo se combinan porcentaje, roles y usuarios:** el flag le llega a un usuario si está **encendido** y,
además, **está en la lista de usuarios concretos** o su rol está entre los marcados (o no hay ninguno marcado)
**y** cae dentro del porcentaje. Ejemplo: "Vendedor, 25 %" = el 25 % de los vendedores; "Vendedor, 25 % +
usuario 7" = eso y, además, el usuario 7 aunque no sea vendedor.

#### Usuarios concretos (beta testers)

Para que un flag le llegue a personas concretas, por ejemplo para que lo prueben antes que nadie:

- En **Editar** (o **Proponer cambio**), _Usuarios concretos_: se busca por nombre, email o ID y se pulsa en
  el usuario. Cada uno sale con su email, su rol ("Beto · Vendedor") y cuándo entró por última vez. Los
  elegidos aparecen arriba; la **X** los quita. Como mucho 100 por ambiente.
- **Salen los que ya entraron** al sistema en ese ambiente: el portal anota a cada usuario (ID, nombre, email y
  rol) cuando su sistema le pide los flags. A alguien que todavía no ha entrado se le puede añadir escribiendo
  su ID o su email y pulsando _Añadir «…» tal cual_ (o Enter). Se guarda su ID; los emails no distinguen
  mayúsculas.
- Los de la lista lo reciben **siempre que el flag esté encendido**, sin importar el porcentaje ni el rol.
  Apagado no le llega a nadie, tampoco a ellos.
- **Solo para ellos:** encendido, **0 %** y la lista. Para abrirlo después a todos, se sube el porcentaje (la
  lista se puede dejar o vaciar).
- **La lista es de cada ambiente:** el usuario 7 de Desarrollo puede ser otra persona en Producción. Por eso
  _Pasar entre ambientes_ copia encendido, porcentaje y roles, pero **no** la lista (el destino conserva la suya).
- Los sistemas envían el ID siempre, y el nombre y el email si el usuario los tiene (paquete de Laravel:
  atributos `name` y `email`, se cambian con `FLAGS_NAME_ATTRIBUTE` y `FLAGS_EMAIL_ATTRIBUTE`; PHP sin
  framework: los busca en la sesión, ver `'name'` y `'email'` en `flags.php`). El portal los guarda en la
  tabla `application_users` (uno por sistema, ambiente e ID; los visitantes sin sesión no cuentan) y los
  vuelve a anotar como mucho cada 10 minutos.
- El buscador solo lo ve quien puede editar o proponer en esa celda.
- En el Historial, Aprobaciones y el Tablero se ve como "· usuarios 7, beto@example.com" (o "+5 usuarios").

#### Ciclo de vida: caducidad, archivar y eliminar

Debajo de cada flag, Admin y Developer ven **Poner caducidad** y **Archivar**.

- **Caducidad** (para los flags temporales: "quitar antes de diciembre"): una fecha opcional. Debajo del flag
  sale "Caduca el 1 dic 2026"; cuando llega, en rojo "Caducado el … · ¿se puede quitar?" y una alerta en el
  Dashboard. **No apaga nada**: es un recordatorio. Se cambia o se quita con **Cambiar caducidad**.
- **Archivar** (Admin y Developer): para los flags que ya no se tocan (el código ya no los consulta, o quedaron
  fijos al 100 %). Sale de la tabla y **ya no se puede cambiar**, pero **los sistemas siguen recibiendo el valor
  que tenía**: para sus usuarios no cambia nada. No deja archivar con cambios programados o propuestas
  pendientes (hay que cancelarlos o esperar a que se decidan).
- Los archivados están debajo de la tabla, en **Archivados (n)**: quién lo archivó, cuándo, su último uso y su
  estado en cada ambiente. **Restaurar** (Admin y Developer) lo devuelve a la tabla tal cual.
- **Eliminar** (solo Admin, solo archivados): los sistemas **dejan de recibirlo** y usan su valor por defecto
  (el diálogo dice cuál). Si el código lo consultó hace poco, avisa. Hay que escribir la key del flag para
  confirmar. Aunque el sistema lo siga declarando, **no vuelve**. El historial se conserva, como
  "Modo oscuro (eliminado)", y ya no se puede volver atrás.
- Archivar, restaurar y la caducidad no piden motivo ni dejan entrada en el Historial (no cambian lo que
  reciben los sistemas). El flag guarda quién lo archivó y quién lo eliminó.

**El porcentaje es estable:** el mismo usuario recibe siempre el mismo resultado. Si se sube del 25 % al 50 %,
los que ya lo tenían lo siguen teniendo.

**Encendido por pasos:** un flag solo se puede **encender** en un ambiente si ya está encendido en los
anteriores: Pruebas necesita Desarrollo, y Producción necesita Desarrollo **y** Pruebas.

| Para encender en… | Tiene que estar encendido en… |
| ----------------- | ----------------------------- |
| Desarrollo        | —                             |
| Pruebas           | Desarrollo                    |
| Producción        | Desarrollo y Pruebas          |

- "Encendido" = activo y con más del 0 %, **o** activo con usuarios concretos (al 0 % con lista le llega a
  esos usuarios). Los roles no cuentan ("Apagado para Vendedor" sigue siendo encendido).
- **Apagar nunca se bloquea** (es lo que se hace en una emergencia), aunque deje Producción encendido y
  Desarrollo apagado. Lo que ya está encendido se puede seguir ajustando (porcentaje, roles).
- **Nadie se lo salta**, ni el Admin.
- Vale en todos los caminos: Editar (sale el aviso "Para encenderlo en Producción primero tiene que estar
  encendido en Pruebas."), Proponer cambio, Aprobar (si mientras tanto alguien apagó Pruebas, no se aplica nada),
  Pasar entre ambientes (de Desarrollo a Producción saltándose Pruebas no deja), Volver atrás y Programar.
- **Cambios masivos:** _Todos: Encender_ de un ambiente enciende los que se puede y salta los demás con el motivo
  ("Búsqueda con IA (falta encenderlo en Pruebas)"). _En todos los ambientes: Encender_ con los tres marcados
  funciona: se encienden en orden, Desarrollo → Pruebas → Producción.
- **Programados:** se comprueba cuando llega la hora (no al programar), así que se puede programar Pruebas a las
  10:00 y Producción a las 11:00. Si a esa hora no se cumple, el cambio queda como **fallido** con el motivo y no
  se reintenta. Programados a la misma hora en varios ambientes se aplican en orden.
- La regla está en `app/Services/RolloutOrder.php`.

### Aprobaciones (cambios propuestos en producción)

Un Developer no cambia producción directamente: la **propone** y un Release Manager o Admin la aprueba.

1. En Feature Flags, en la celda de producción, el Developer ve **Proponer cambio** (en vez de "Solo lectura"):
   encendido, porcentaje, roles y motivo. La celda muestra "1 propuesta pendiente" hasta que se decida.
2. Menú **Aprobaciones** (con el número de pendientes para quien puede aprobarlas): cada propuesta con quién la
   hizo, el motivo y, por flag, cómo está ahora y cómo quedará. Avisa si el flag cambió después de proponerlo.
3. **Aprobar** aplica todos sus flags juntos, a nombre de quien aprueba; en el Historial queda
   "Aprobado (#N, propuesto por …): motivo". Si alguien está editando uno de esos flags, no se aplica ninguno
   y se puede reintentar. **Rechazar** pide el motivo y no cambia nada. Quien la propuso la puede **Retirar**.
4. Debajo, las últimas 30 decididas, con quién y por qué.

### Pasar entre ambientes

Botón **Pasar entre ambientes** en Feature Flags (o `/promote`). Se elige la aplicación, el origen y el destino
(por defecto Pruebas → Producción) y se ven **solo los flags que son distintos**: el valor en el origen y el
actual en el destino. Se marcan los que se quieren copiar (encendido, porcentaje y roles) y se escribe un motivo.
La lista de usuarios concretos **no se copia**: cada ambiente conserva la suya. Los archivados no salen.

- Si tu rol puede cambiar el destino, se copian al momento, todos o ninguno (si alguien está editando uno, no se
  copia nada). En producción se pide escribir su nombre (`Producción`, con tilde) para confirmar. En el Historial: "Copiado de Pruebas: …".
- Si eres Developer y el destino es producción, se crea **una propuesta** con todos los marcados, que se aprueba
  en Aprobaciones.
- Con un rol que no puede cambiar el destino, solo se ven las diferencias.

### Avisos por correo

- **Cambios en producción:** cada acción (un cambio, uno masivo, una aprobación, Volver atrás, un programado…)
  manda **un solo correo** por aplicación con cada flag: antes → después, quién y por qué, y un enlace al
  historial. Lo reciben los Admin y Release Manager activos, menos quien hizo el cambio, y los correos de
  `FLAGS_NOTIFY_EMAILS` (separados por comas). Los ambientes que avisan se cambian con
  `FLAGS_NOTIFY_ENVIRONMENTS` (por defecto `production`).
- **Propuestas:** al proponer, correo a quienes pueden aprobarla; al aprobar o rechazar, a quien la propuso.
- El correo sale por la configuración de correo del portal (`MAIL_*` del `.env`). En local `MAIL_MAILER=log`:
  no se envía, se escribe en `storage/logs/laravel.log`. Slack o Teams, más adelante.

### Seguridad: verificación en dos pasos y copias de seguridad

- **Verificación en dos pasos obligatoria para el Admin:** sin ella, cualquier página lo lleva a Ajustes →
  Seguridad (tras confirmar la contraseña) hasta que la active con una app (Google Authenticator, Authy…).
  Los roles que la necesitan se cambian con `FLAGS_REQUIRE_TWO_FACTOR` (por defecto `admin`; por ejemplo
  `admin,release_manager`; vacío = nadie). La lista de **Usuarios** muestra quién la tiene.
- **Copias de seguridad:** guardan la base completa con `pg_dump`, comprimida, en `storage/app/backups`
  (`feature_flags-AAAA-MM-DD-HHMM.sql.gz`, solo legible por su dueño). Si una falla, no deja archivos a medias.
    - El Admin las maneja en el menú **Copias de seguridad**: ve las que hay, las **descarga**, hace una **ahora**
      y elige **a qué hora se hace la diaria** (en su hora, la del navegador) y **de cuántos días se guardan** (las más antiguas se borran solas al hacer una nueva). Se
      guarda en la base (tabla `settings`). Desde la terminal, `php artisan flags:backup` hace lo mismo que el
      botón.
    - Mientras el Admin no lo cambie, valen `FLAGS_BACKUP_AT` (por defecto 03:00 UTC, las 23:00 en Venezuela) y
      `FLAGS_BACKUP_KEEP_DAYS` (14 días). La carpeta se cambia con `FLAGS_BACKUP_PATH`.
    - **La copia diaria solo se hace si el scheduler está en marcha a esa hora** (en local, con
      `composer run dev` abierto): elige una hora en la que el portal suela estar encendido.
    - El Dashboard avisa al Admin si la última tiene más de 36 horas o no hay ninguna, con un enlace a la página.
    - Restaurar: `gunzip -c storage/app/backups/feature_flags-....sql.gz | psql -h 127.0.0.1 -U feature_flags feature_flags`
      (reemplaza las tablas existentes).
    - Las copias están en la misma máquina: para que sirvan si se pierde el disco, hay que copiarlas a otro sitio
      (otro servidor, un disco externo, la nube) o apuntar `FLAGS_BACKUP_PATH` a una carpeta sincronizada.

### 4.2 Aplicaciones

Menú **Aplicaciones**. Lista todas, las pendientes primero:

| Columna         | Qué muestra                                                                                                                               |
| --------------- | ----------------------------------------------------------------------------------------------------------------------------------------- |
| Aplicación      | Nombre y key.                                                                                                                             |
| Estado          | Pendiente o Aprobada (con quién y cuándo la aprobó).                                                                                      |
| Flags           | Aprobada: flags que tiene. Pendiente: flags que su código ya ha usado ("detectados").                                                     |
| Roles           | Los roles de sus usuarios que ha visto el portal.                                                                                         |
| Tokens          | Una línea por ambiente (Desarrollo, Pruebas, Producción): "sin token", "sin usar" o "usado hace X", con su botón **Generar** o **Nuevo**. |
| Última conexión | Cuándo consultó al portal por última vez.                                                                                                 |

Botones:

- **Nueva aplicación** (Admin y Developer): nombre, si se quiere la key, y **Primer token, para el ambiente**
  (por defecto Desarrollo; el Developer solo puede elegir Desarrollo o Pruebas). Muestra el token, de qué
  ambiente es, lo que hay que poner en el `.env` del sistema y el botón **Descargar archivos de conexión**
  (zip con el paquete, `INSTALAR.md` y `flags.env` con el token). **Se ve una sola vez.**
- **Aprobar** (Admin): crea sus flags y desde ese momento los recibe.
- **Desconectar** (Admin): deja de recibir flags (usa sus valores por defecto). Sus flags e historial se
  conservan; se puede volver a aprobar.
- **Generar** (columna Tokens, en un ambiente "sin token"): crea el token de ese ambiente. Admin, cualquiera;
  Developer, solo Desarrollo y Pruebas. Así se lleva un sistema a producción: el Admin genera el token de
  Producción y se pone en el `.env` del servidor de producción.
- **Nuevo** (solo Admin, pide confirmación): reemplaza el token de ese ambiente; el anterior deja de funcionar
  al momento. Los de los otros ambientes no cambian y la aplicación sigue aprobada. Sirve si se perdió o se filtró.
- Cada token **solo lee su ambiente**: con el de Desarrollo, el portal rechaza (403) las consultas a Pruebas o
  Producción. Así nadie de desarrollo tiene en su máquina algo que lea producción.
- **Eliminar** (Admin, pide escribir el nombre para confirmar): la aplicación desaparece del portal y su
  token deja de funcionar. Si nunca se cambió ninguno de sus flags, se borra por completo. Si tiene
  historial, este se conserva (el historial no se puede borrar) y la muestra como "Nombre (eliminada)";
  su key queda libre para crear otra aplicación con el mismo nombre.

### 4.3 Historial

Menú **Historial**. Cada cambio queda registrado, también los intentos rechazados por falta de permiso
(en rojo). Muestra quién, cuándo, qué flag (y de qué aplicación), en qué ambiente, el valor anterior y el nuevo,
el motivo y la IP. Se puede filtrar por aplicación, usuario, flag, ambiente, resultado y fechas. Al elegir una
aplicación, el filtro de flags muestra solo los suyos; las aplicaciones eliminadas también aparecen, como
"(eliminada)", porque su historial se conserva. Nadie puede editarlo ni borrarlo.

**Volver atrás:** en cada cambio aplicado hay un botón que deja el flag como estaba **antes** de ese cambio.
Muestra cómo está ahora y cómo quedará, avisa si hubo cambios después (también se pierden) y pide un motivo.
Sigue las mismas reglas que editar: solo aparece si tu rol puede cambiar ese ambiente, y si alguien lo está
editando hay que esperar. El registro original no se toca: se crea uno nuevo con el motivo
"Volver atrás (#N): …". No aparece en los rechazados, en las aplicaciones eliminadas ni cuando el flag ya está así.

### 4.4 Tablero

Menú **Tablero** (todos los roles). Muestra en columnas, al estilo Kanban, por dónde va cada cambio de un flag
y quién lo hizo:

| Columna        | Qué hay                                                                        | Quién aparece    |
| -------------- | ------------------------------------------------------------------------------ | ---------------- |
| **Propuesto**  | Propuestas de producción esperando aprobación                                  | quien propuso    |
| **Programado** | Cambios programados que aún no llegan a su hora (los de una misma vez, juntos) | quien programó   |
| **Aplicado**   | Cambios hechos (también los aprobados y los programados ya aplicados)          | quien lo aplicó  |
| **Rechazado**  | Propuestas rechazadas, con quién las rechazó y por qué                         | quien propuso    |
| **Revertido**  | Cambios hechos con "Volver atrás"                                              | quien lo deshizo |

Cada tarjeta muestra la aplicación, el ambiente, los flags con su valor de antes → después, el motivo y
cuándo. Se filtra por aplicación, ambiente y **persona**; para una persona, en Propuesto y Rechazado sale lo
que propuso o lo que decidió. Lo pendiente (Propuesto y Programado) se ve siempre; lo terminado, de los
últimos 7, 30 o 90 días. Aplicado, Rechazado y Revertido muestran las 10 más recientes (el número de
arriba es el total) y debajo un enlace "Ver las N" al Historial, con los mismos filtros, o a Aprobaciones.

Es solo de lectura: no se arrastran tarjetas. Al pulsar una se va a donde se actúa: **Aprobaciones**
(aprobar, rechazar, retirar), **Feature Flags** (cancelar lo programado) o **Historial** (volver atrás).
Los intentos rechazados por falta de permiso no salen aquí; están en el Historial.

### 4.6 Reporte de errores

Menú **Errores**. Reúne tres tipos:

| Tipo                         | Cómo llega                                        | Qué se ve                                                                                                                                     |
| ---------------------------- | ------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------- |
| **Fallo del portal**         | Solo: cualquier error interno (500) del portal    | Mensaje, archivo y línea, dirección, usuario y traza                                                                                          |
| **Sistema conectado**        | Solo: las llamadas a la API que el portal rechaza | Token inválido o revocado, aplicación pendiente, ambiente equivocado, datos mal enviados, demasiadas peticiones; con su aplicación y ambiente |
| **Reportado por un usuario** | A mano: botón **Reportar un problema**            | Título, qué pasó y, opcional, aplicación, ambiente y dónde pasó                                                                               |

- Los automáticos iguales se agrupan en una fila con un contador (**Veces**): un sistema mal configurado consulta
  cada pocos segundos. Los manuales, uno por reporte.
- **Resuelto** lo quita de los abiertos sin borrarlo; si vuelve a pasar, sale una fila nueva. **Reabrir** lo
  deshace, y _Marcar todos los abiertos como resueltos_ actúa sobre lo filtrado.
- Admin y Developer ven todo (con el número de abiertos junto a **Errores** en el menú y una alerta en el
  Dashboard si hubo actividad en 24 h). Release Manager y Viewer reportan y ven solo lo que reportaron.
- **Exportar CSV** e **Imprimir / PDF** (página lista para "Guardar como PDF"), con los filtros aplicados.
- Se borran solos a los 90 días de la última vez que pasaron (tarea diaria del programador).

### 4.5 Dashboard

Lo primero que se ve al entrar. De arriba abajo:

- **Cifras:** cambios de los últimos 30 días, intentos rechazados de la semana, aplicaciones conectadas y
  flags que alguien está editando ahora.
- **Alertas** (o "Todo en orden"):
    - aplicaciones **pendientes de aprobar** (con enlace para aprobarlas);
    - aplicaciones aprobadas que **no se conectan** desde hace más de 24 horas, o nunca: el sistema puede
      estar caído o simplemente sin uso;
    - **módulos apagados en producción**: sus usuarios están viendo "Función no disponible";
    - **flags sin uso**: los que el código de cada sistema no consulta desde hace más de 30 días, agrupados
      por aplicación. Los sistemas informan el uso desde el 2026-10-29, así que un flag que nunca se usó solo
      cuenta cuando ya hay 30 días de datos (a partir del 2026-11-28). Los archivados no salen;
    - **flags caducados**: los que tienen fecha de caducidad y ya llegó (no se apagan solos);
    - **errores recientes** (Admin y Developer): errores abiertos con actividad en las últimas 24 horas.
- **Aplicaciones:** una tarjeta por sistema con su estado, última conexión y cuántos flags tiene encendidos
  en cada ambiente; "Ver sus flags" lleva a su pestaña en Feature Flags.
    - **Consultas al portal** (su tráfico): cuántas veces pidió sus flags en los últimos 30 días y hoy, con un
      minigráfico por día. El portal empezó a contarlas el 2026-10-28. No son visitas exactas: cada sistema
      guarda la respuesta unos segundos (30 en PHP; en Laravel, `FLAGS_CACHE_TTL`), así que muchas páginas seguidas cuentan
      como una consulta. Sirve para ver la actividad: un sistema que deja de consultar está caído o sin uso.
- **Cambios por día** (gráfico de 30 días; al pasar el ratón muestra el día, y "Ver como tabla" da los
  números) y **Actividad reciente**: los últimos cambios y quién está editando qué ahora mismo.

---

## 5. Conectar un sistema

Sirve para cualquier proyecto **Laravel 12 o 13 con PHP 8.3+**. Solo se admiten versiones con soporte de
seguridad: Composer no deja instalar el paquete en un sistema más antiguo.
No hay que cambiar su código ni su base de datos. Ejemplo: un sistema llamado **Almacén**.
Para sistemas PHP sin framework, ver [Sistemas PHP sin framework](#sistemas-php-sin-framework).

### Paso 1: crear la aplicación en el portal

Admin o Developer: **Aplicaciones → Nueva aplicación** → nombre `Almacén` → primer token para
**Desarrollo** (el valor por defecto) → **Crear y generar token**.
En el diálogo, pulsar **Descargar archivos de conexión**: se descarga `conexion-almacen.zip` con

- `flags-client/`: el paquete,
- `INSTALAR.md`: estos mismos pasos, y que el token es solo de ese ambiente,
- `flags.env`: las líneas del `.env` con la URL del portal y el token.

El token no se vuelve a mostrar: guardar el zip en un sitio seguro. Es **solo de Desarrollo**: para el
servidor de pruebas o el de producción se genera otro en la fila de ese ambiente (ver
[Llevar un sistema a producción](#llevar-un-sistema-a-producción)).

### Paso 2: instalar el paquete en el sistema

Descomprimir el zip y, desde la raíz del proyecto, copiar la carpeta `flags-client` **dentro de
`packages/`** (no en la raíz del proyecto):

```fish
mkdir -p packages
cp -r /ruta/del/zip/descomprimido/flags-client packages/
composer config repositories.flags-client path packages/flags-client
composer require flags-portal/client:@dev
```

Tiene que quedar `mi-proyecto/packages/flags-client/composer.json`. Si Composer dice _"The `url` supplied
for the path (packages/flags-client) repository does not exist"_, la carpeta no está ahí.

> El paquete va dentro del proyecto porque todavía no hay un repositorio donde publicarlo. Cuando exista
> (Gitea, por ejemplo), solo cambia la primera línea.

### Paso 3: el `.env`

Añadir al `.env` del proyecto el contenido de `flags.env`:

```
FLAGS_URL=http://localhost:8000
FLAGS_TOKEN=<el token>

# Token de Desarrollo: solo sirve en un sistema con APP_ENV=local.
# Si este servidor usa otro APP_ENV, descomenta la línea siguiente:
# FLAGS_ENVIRONMENT=development
```

El ambiente se deduce de `APP_ENV` (`production` → `production`, `staging` → `staging`, el resto →
`development`). Normalmente no hace falta `FLAGS_ENVIRONMENT`: solo si el `APP_ENV` del servidor no
coincide con el ambiente del token. El portal comprueba que el ambiente pedido es el del token
(**dos cerrojos**): si no coincide, rechaza la consulta y el sistema usa sus valores por defecto.

### Paso 4: comprobar

```fish
php artisan config:clear
php artisan flags:status
```

```
Portal:   http://localhost:8000
Token:    configurado
Ambiente: development
Módulos:  2 detectados en las rutas

Conectada, pero pendiente de aprobación: un Admin debe aprobarla en el portal (Aplicaciones).
```

En ese momento el portal ya conoce sus módulos: en **Aplicaciones** aparece "2 detectados".

### Paso 5: aprobar

Admin: **Aplicaciones** → Almacén → **Aprobar**. Aparece su pestaña en **Feature Flags** con sus módulos,
todos encendidos. Las rutas o flags nuevos que aparezcan después se añaden solos.

**Eso es todo.** No hay que tocar el código del sistema ni declarar nada. Si el sistema tiene desactivado
el descubrimiento de paquetes de Laravel, ver el README del paquete (`flags-client/README.md`).

### Llevar un sistema a producción

1. Admin: **Aplicaciones** → fila del sistema → columna Tokens → **Producción** → **Generar**.
2. Poner ese token en el `.env` del **servidor de producción** (con `APP_ENV=production` y la `FLAGS_URL`
   real del portal). No copiar el `.env` de desarrollo.
3. En el script de despliegue, antes de desplegar: `php artisan flags:check`. Si falla, no se despliega.

`flags:check` falla si faltan `FLAGS_URL` o `FLAGS_TOKEN`; si `APP_ENV=production` y el ambiente no es
`production`; si `APP_ENV=production` y `FLAGS_URL` es local (`localhost`, `127.0.0.1`, `*.test`, `*.local`…);
o si el portal rechaza el token (de otro ambiente, inválido o portal caído). Si todo va bien:
"Correcto: este sistema lee los flags de «production» con un token de ese ambiente." Con la aplicación
pendiente solo avisa.

### Módulos detectados

Las URL que empiezan igual forman un módulo:

| Rutas del sistema                                          | Módulo en el portal                                                                                       |
| ---------------------------------------------------------- | --------------------------------------------------------------------------------------------------------- |
| `/productos`, `/productos/crear`, `/productos/{id}/editar` | Módulo productos (`modulo-productos`)                                                                     |
| `/reportes`, `/reportes/ventas`, `/reportes/stock`         | Módulo reportes (`modulo-reportes`) con los submódulos `modulo-reportes-ventas` y `modulo-reportes-stock` |
| `/api/clientes`, `/api/clientes/{id}`                      | `modulo-api-clientes`                                                                                     |

- **Submódulos (dos niveles como máximo):** el tramo siguiente de la URL es un submódulo. No cuentan los
  parámetros (`{id}`) ni las acciones (`create`, `edit`, `crear`, `editar`…). Si el módulo está apagado, sus
  submódulos también, aunque estén encendidos. Se desactivan con `FLAGS_SUBMODULES=false` (un solo nivel).
- Un flag declarado en `config/flags.php` puede ir dentro de un módulo con `'parent' => 'modulo-pedidos'`:
  sale bajo él en el portal y se apaga con él.

- **Apagar un módulo** en el portal hace que todas sus URL muestren el aviso **"Función no disponible"**
  ("desactivada por el momento, por mantenimiento o porque aún no está habilitada"), con botones para volver.
  Responde con el código 503 (el de "en mantenimiento") y, en peticiones AJAX o de API, con un JSON con el mismo
  mensaje. El resto del sistema sigue igual. El texto se cambia en `config/flags.php` → `disabled` (o con
  `FLAGS_DISABLED_TITLE` y `FLAGS_DISABLED_MESSAGE` en el `.env`), y el diseño creando la vista
  `resources/views/flags/disabled.blade.php` (recibe `$title`, `$message` y `$backAt`). En PHP sin framework, en
  `CONFIG`: `disabled_title` y `disabled_message`.
- <a id="aviso-de-cortes-programados"></a>**Aviso de cortes programados:** si en el portal se programa un corte
  con **Avisar a los usuarios**, los dos clientes (Laravel y PHP sin framework) lo anuncian solos:
    - antes del corte, un aviso al pie de cada página: "«Módulo Pedidos» no estará disponible hoy de 9:00 a 13:00"
      (se puede cerrar; no vuelve a salir para ese corte);
    - durante el corte, "Función no disponible" añade "Vuelve a estar disponible hoy a las 13:00" (y `back_at`
      en el JSON).

    La hora se muestra con la del navegador del usuario, aunque el sistema esté en UTC. El aviso solo sale en
    páginas que ya consultaron los flags (el menú, un módulo…) y, con Inertia, al cargar la página entera. Se
    desactiva con `FLAGS_NOTICE_BANNER=false` (en PHP sin framework, `'notice_banner' => false`); para mostrarlo
    con el diseño propio, `Flags::upcoming()` devuelve los cortes que hay que anunciar.

- Nunca son módulos: la portada, el inicio de sesión (`login`, `logout`, `password`…) ni las herramientas
  internas, para que apagar algo no deje a nadie fuera.
- Esto controla **pantallas y URL completas**. Para apagar algo dentro de una pantalla (un botón, un cálculo)
  hay que preguntar por el flag en el código (sección 6).
- Un sistema que ya tiene sus propios flags de módulo puede desactivar la detección con `FLAGS_MODULES=false`.

### Sistemas PHP sin framework

Para sistemas hechos con PHP "a mano" (páginas `.php` sueltas, `mysqli`, `session_start()`…), sin Laravel
ni Composer. Requieren **PHP 8.3+**; en un PHP más antiguo el archivo no se conecta y todo sigue igual.

1. En el diálogo del token, elegir **PHP sin framework** y pulsar **Descargar archivos de conexión**.
   El zip trae un solo archivo, `flags.php`, con la URL del portal, el token y su ambiente
   (`'environment' => 'development'`, por ejemplo) ya puestos, e `INSTALAR.md`. Para otro servidor (pruebas,
   producción) se genera el token de ese ambiente y se descarga su propio `flags.php`.
2. Copiar `flags.php` en la raíz del sistema.
3. Cargarlo en todas las páginas. Depende de cómo esté hecho el sistema:
    - **Si tiene un archivo que gestiona la conexión** (lo normal: el de la base de datos, `conexion.php`,
      `config.php`, `db.php`…), agregar **una línea** al principio de ese archivo:
        ```php
        require_once __DIR__ . '/flags.php';
        ```
    - **Si no tiene un archivo que gestione las conexiones** (cada página abre la suya con `new mysqli(...)`),
      no se toca el código: se le pide a PHP que cargue `flags.php` antes de cada página, siempre con la
      ruta completa:
        - servidor de PHP, desde la raíz del sistema: `php -d auto_prepend_file=$PWD/flags.php -S localhost:8080`
          (hay que arrancarlo siempre así);
        - Apache con mod_php (XAMPP, LAMP): `php_value auto_prepend_file "/ruta/completa/flags.php"` en el
          `.htaccess` de la raíz;
        - PHP-FPM (Nginx): `auto_prepend_file = "/ruta/completa/flags.php"` en un `.user.ini` en la raíz.
4. **Recomendado:** comprobar desde la raíz del sistema con `php flags.php`. Debe decir "Conectada, pero
   pendiente de aprobación" y listar los módulos. No es obligatorio, porque la primera visita a cualquier
   página hace lo mismo, pero así se sabe al momento si la conexión funciona y el portal conoce todos los
   módulos antes de aprobarla.
5. Aprobar la aplicación en el portal, como en el paso 5.

Diferencias con el paquete de Laravel:

- **Cada página es un módulo** y las páginas de lo mismo se agrupan quitando la acción del principio y el
  plural del final:

    | Páginas del sistema                                             | Módulo en el portal |
    | --------------------------------------------------------------- | ------------------- |
    | `productos.php`, `eliminar_producto.php`, `lista_productos.php` | `modulo-producto`   |
    | `ventas.php`, `lista_ventas.php`                                | `modulo-venta`      |
    | `pdf/generar.php` (solo una acción: cuenta la carpeta)          | `modulo-pdf`        |

    Nunca son módulos `index.php`, `login.php`, `logout.php`, `salir.php`, `registro.php` ni `recuperar.php`.

- **Los módulos aparecen al conectar:** con `php flags.php` o con la primera visita, `flags.php` recorre
  los `.php` del sistema (y lo repite cada hora para descubrir páginas nuevas). Cada módulo llega con la
  descripción "Páginas: …"; lo que hace se puede escribir en el portal. No cuentan como páginas los archivos
  que otros incluyen (`conexion.php`, `header.php`…) ni las librerías: carpetas con archivos que se
  incluyen desde fuera de ellas (`includes/`, `fpdf/`…), además de `vendor/` y `node_modules/`.
- `ajax.php` tampoco es nunca un módulo: suele servir a varias pantallas.
- El **usuario** se toma de la sesión: `$_SESSION['idUser']`, `id_usuario`, `user_id`, `id`, `usuario`…
  (la primera que exista). El **rol**, solo si se indica su clave en `'role'`.
- Todo se ajusta al principio de `flags.php`, en `CONFIG`: el ambiente, las claves de sesión del usuario y
  del rol, las páginas que no son módulo (`'ignore' => ['ajax', 'chart']`, útil para archivos que usan
  varias pantallas) y las que van a otro módulo (`'map' => ['generar' => 'venta']`).
- En el código: `Flags::enabled('nuevo-reporte')`, igual que en Laravel.
- **Nombre y descripción de cada módulo:** se pueden declarar en `'flags'` de `CONFIG`, con la key del
  módulo y `'default' => true`. Así aparecen en el portal desde el principio, sin esperar a que se visiten,
  y con un texto que explica qué hace.

---

## 6. Usar los flags en el código

Opcional: los módulos ya funcionan sin tocar el código. Esto sirve para controlar partes más pequeñas.

**En PHP** (cualquier controlador, servicio, job…):

```php
use Flags;

if (Flags::enabled('nuevo-reporte')) {
    // comportamiento nuevo
}

// Segundo parámetro = valor por defecto: encendido mientras el portal no diga otra cosa.
if (Flags::enabled('module-stock', true)) { ... }
```

**Bloquear rutas enteras** (con el flag apagado muestran el aviso "Función no disponible"):

```php
Route::get('stock', 'StockController@index')->middleware('flag:module-stock');
Route::get('stock', 'StockController@index')->middleware('flag:module-stock,true'); // encendido por defecto
```

**En Blade:**

```blade
@flag('nuevo-reporte')
    <a href="/reportes/nuevo">Nuevo reporte</a>
@else
    <a href="/reportes">Reportes</a>
@endflag
```

**En Vue con Inertia:** compartir `Flags::all()` en `HandleInertiaRequests::share()` (p. ej. como `flags`) y
leerlos en los componentes con un composable pequeño:

```ts
// resources/js/composables/useFlag.ts
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

export function useFlag(key: string) {
    const page = usePage();
    return computed(
        () => (page.props.flags as Record<string, boolean>)?.[key] ?? false,
    );
}
```

**Agregar un módulo o flag nuevo:** basta con usarlo en el código. La primera vez que se ejecuta ese código,
el paquete se lo informa al portal y el flag aparece en la pestaña de la aplicación, con el valor por defecto
que se indicó (`Flags::enabled('x', true)` → encendido). Lo ya decidido en el portal nunca se toca.

**Nombre y descripción bonitos (opcional):** sin declarar nada, el portal muestra la key ("Module stock").
Para darles nombre, publicar la configuración (`php artisan vendor:publish --tag=flags-config`) y añadir:

```php
'flags' => [
    'module-stock' => ['name' => 'Módulo Stock', 'description' => 'Inventario.', 'default' => true],
],
```

**Caché:** la respuesta del portal se guarda `FLAGS_CACHE_TTL` segundos (30 por defecto).
Un cambio en el portal puede tardar ese tiempo en notarse.

---

## 7. Roles del sistema conectado

Opcional. Si los usuarios del sistema tienen un rol, el portal puede encender un flag solo para algunos.

- Si el rol es un atributo del usuario: `FLAGS_ROLE_ATTRIBUTE=role` (o `perfil`, `tipo`…) en el `.env`.
- Si se calcula de otra forma, en `AppServiceProvider::boot()`:
    ```php
    Flags::resolveRoleUsing(function ($user) {
        return $user->perfil->codigo;
    });
    ```
- Los roles se descubren solos, igual que los flags: aparecen en el portal en cuanto entra un usuario con
  ese rol. Para mostrarlos con un nombre legible, en `config/flags.php`: `'roles' => ['ADM' => 'Administrador']`.

**Probar flags por rol:** en el portal, limitar un flag en Desarrollo a un rol (_Solo estos roles_). Un usuario
del sistema con ese rol lo recibe encendido y los demás, apagado.

**Apagar un módulo solo para algunos roles** (desde el 2026-11-09). Sirve cuando hay **una sola copia** del
sistema (sin servidores separados por ambiente) y se quiere trabajar en un módulo sin que lo vean los usuarios:

1. En Feature Flags, **Editar** la celda del módulo en el ambiente que lee el sistema (el de su token; lo dice
   `php artisan flags:status` en el sistema y la cabecera de cada ambiente en el portal).
2. En _Roles_, **Apagar para estos roles** y marcar los roles que no deben verlo. Motivo y Guardar.
3. Los demás roles siguen viendo el módulo. A los marcados les desaparece del menú (si el sistema lo oculta con
   el flag) y, si entran por la URL, ven el aviso de mantenimiento (503). La celda muestra "Apagado para …".
4. Al terminar: _Todos los roles_ y Guardar.

Por dentro se guarda la lista de los roles que **sí** lo reciben (aquí, solo Admin), así que los sistemas no
cambiaron. Si aparece un rol nuevo mientras está así, tampoco lo ve (lo más seguro durante un mantenimiento).
No se puede marcar todos los roles: para eso se apaga el módulo.

---

## 8. Qué pasa si…

| Situación                                                               | Resultado                                                                                                                                                                                                             |
| ----------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| El portal se cae                                                        | El sistema sigue funcionando con los valores por defecto. No se añaden esperas extra.                                                                                                                                 |
| La aplicación está pendiente o desconectada                             | Valores por defecto; igualmente informa sus flags al portal.                                                                                                                                                          |
| Falta `FLAGS_URL` o `FLAGS_TOKEN`                                       | Valores por defecto. `flags:status` lo indica.                                                                                                                                                                        |
| Se pierde o se filtra un token                                          | Un Admin pulsa **Nuevo** en la fila de ese ambiente y se cambia en el `.env`. El anterior deja de valer; los de los otros ambientes, no.                                                                              |
| Se copia el `.env` de desarrollo a un servidor con `APP_ENV=production` | El portal rechaza la consulta (403, token de otro ambiente): el sistema usa sus valores por defecto (módulos encendidos, funciones nuevas apagadas) y lo deja en el log. `flags:check` lo detecta antes de desplegar. |
| Se reinicia la base del portal (`migrate:fresh`)                        | Los tokens dejan de valer: hay que generar uno nuevo para cada sistema.                                                                                                                                               |
| Un usuario no ha iniciado sesión                                        | Se consulta como el usuario `guest`.                                                                                                                                                                                  |
| Dos aplicaciones tienen un flag con la misma key                        | No hay conflicto: son flags distintos, uno por aplicación.                                                                                                                                                            |
| Se deja de usar un flag en el código                                    | Sigue en el portal (podría usarse en una pantalla que hoy nadie abrió).                                                                                                                                               |
| Se apaga un módulo                                                      | Todas sus URL muestran "Función no disponible"; el resto del sistema funciona igual.                                                                                                                                  |
| Se agregan rutas nuevas al sistema                                      | Sus módulos aparecen solos en el portal, encendidos.                                                                                                                                                                  |
| Se cambia el rol de un usuario                                          | Se aplica en la siguiente consulta: la caché va por usuario y rol.                                                                                                                                                    |
| Se intenta encender en Producción algo apagado en Pruebas               | No deja (ni al Admin): primero hay que encenderlo en Desarrollo y Pruebas. Apagar sí se puede siempre.                                                                                                                |

---

## 9. Referencia de la API

El paquete ya hace estas llamadas; esto sirve para depurar o para conectar algo que no sea Laravel.
Todas las peticiones llevan `Authorization: Bearer <token de la aplicación>` y responden JSON.
El token es de un ambiente: `GET /api/flags` solo lee ese ambiente; `POST /api/sync` acepta cualquier token
de la aplicación.

### `GET /api/flags/{ambiente}?user=ID&role=ROL&email=EMAIL&name=NOMBRE` — consultar flags

Límite: 120 por minuto. `role`, `email` y `name` son opcionales. El portal anota al usuario (ID, nombre, email
y rol) para el buscador de usuarios concretos. Los flags archivados se siguen enviando; los eliminados no.

```json
{
    "application": "almacen",
    "environment": "production",
    "user": "7",
    "role": "manager",
    "flags": { "module-stock": true, "barcode-scanner": false },
    "notices": {
        "module-stock": {
            "name": "Módulo Stock",
            "notice_from": "2026-11-02T13:00:00+00:00",
            "off_from": "2026-11-03T13:00:00+00:00",
            "back_at": "2026-11-03T17:00:00+00:00"
        }
    }
}
```

`notices` (siempre presente, `{}` si no hay): cortes programados **con aviso**, uno por flag. `notice_from` es
desde cuándo avisar, `off_from` cuándo se apaga y `back_at` cuándo vuelve (`null` si no se sabe). Si el flag ya
está apagado, `notice_from` y `off_from` van en `null`. Lo que se muestra depende de la hora: lo decide el cliente.

### `POST /api/sync` — informar flags y roles nuevos

Funciona aunque la aplicación esté pendiente. Solo añade: nunca borra ni cambia el estado de un flag.
Todos los campos son opcionales salvo `key` y `value`.

```json
{
    "flags": [
        {
            "key": "module-stock",
            "name": "Módulo Stock",
            "description": null,
            "default": true
        }
    ],
    "roles": [{ "value": "manager", "label": "Encargado" }],
    "used": ["module-stock", "nuevo-reporte"]
}
```

`used` son los flags que consultó el código (`Flags::enabled`, `@flag`, `flag:x`, los módulos al entrar en
sus páginas). Los clientes los informan como mucho una vez por hora cada uno y el portal guarda la fecha
como "último uso". `Flags::all()` no cuenta como uso, porque devuelve todos aunque no se usen.

```json
{ "application": "almacen", "status": "approved", "created": ["module-stock"] }
```

| Código                  | Significado                                                                      |
| ----------------------- | -------------------------------------------------------------------------------- |
| 401                     | Token inválido o ausente.                                                        |
| 403                     | La aplicación está pendiente de aprobación (solo en `GET /api/flags`).           |
| 403 `wrong_environment` | El token es de otro ambiente (solo en `GET /api/flags`; no cuenta como tráfico). |
| 404                     | Ambiente inexistente.                                                            |
| 422                     | Datos inválidos (falta `user`, key con espacios, etc.).                          |

Ejemplo del 403 por ambiente:

```json
{
    "message": "Este token es de «Desarrollo» (development) y no puede leer «Producción» (production). Usa el token de ese ambiente o revisa APP_ENV / FLAGS_ENVIRONMENT.",
    "status": "wrong_environment",
    "token_environment": "development"
}
```

Probar con curl (con un token de Producción):

```fish
curl -H "Authorization: Bearer <token>" -H "Accept: application/json" \
  "http://localhost:8000/api/flags/production?user=1"
```

---

## 10. Comandos útiles

| Comando                                         | Dónde                     | Para qué                                                                                                    |
| ----------------------------------------------- | ------------------------- | ----------------------------------------------------------------------------------------------------------- |
| `composer run dev`                              | portal                    | Arrancar el portal en local.                                                                                |
| `php artisan migrate --seed`                    | portal                    | Al instalar: tablas y los tres ambientes.                                                                   |
| `php artisan flags:admin`                       | portal                    | Crear un Admin (el primero, al instalar).                                                                   |
| `php artisan migrate`                           | portal, sistema conectado | Aplicar migraciones nuevas sin borrar datos.                                                                |
| `php artisan flags:status`                      | sistema conectado         | Comprobar la conexión y ver sus flags. Falla si el token es de otro ambiente.                               |
| `php artisan flags:check`                       | sistema conectado         | Antes de desplegar: comprobar que lee los flags de su ambiente. Falla (código 1) si no.                     |
| `php artisan vendor:publish --tag=flags-config` | sistema conectado         | Crear `config/flags.php` para personalizar.                                                                 |
| `php artisan config:clear`                      | todos                     | Tras cambiar el `.env`.                                                                                     |
| `php artisan test`                              | portal                    | Ejecutar los tests (base `feature_flags_test`; cargan sus propios datos de ejemplo, `DemoSeeder`).          |
| `php artisan flags:run-scheduled`               | portal                    | Aplicar ya los cambios programados que tocan (lo hace el scheduler cada minuto).                            |
| `php artisan flags:backup`                      | portal                    | Copia de seguridad de la base ahora (el scheduler la hace cada día; también desde **Copias de seguridad**). |
| `php artisan schedule:list`                     | portal                    | Ver las tareas automáticas y cuándo tocan.                                                                  |

---

## 11. Solución de problemas

**El sistema no recibe los cambios del portal.**
Esperar `FLAGS_CACHE_TTL` segundos: es lo que el sistema guarda la respuesta del portal. Comprobar que la aplicación está **Aprobada** y que el ambiente que se edita es el de
`flags:status`.

**`flags:status` dice "No se pudo conectar con …".**
El portal no está en marcha o `FLAGS_URL` está mal.

**`flags:status` dice "El portal respondió 401: Token inválido o ausente."**
El token no es el actual (se reemplazó con **Nuevo** o se reinició la base del portal). Un Admin genera uno
nuevo en la fila de ese ambiente. Tras cambiar el `.env`: `php artisan config:clear`.

**`flags:status` o `flags:check` dicen "El portal respondió 403: Este token es de «Desarrollo»…".**
El token es de otro ambiente que el que pide el sistema. Usar el token del ambiente correcto (generarlo en
**Aplicaciones** → Tokens) o revisar `APP_ENV` / `FLAGS_ENVIRONMENT`.

**`flags:check` dice "FLAGS_URL apunta a localhost, una dirección local…".**
Con `APP_ENV=production`, `FLAGS_URL` tiene que ser la dirección real del portal.

**`flags:status` dice "Faltan FLAGS_URL o FLAGS_TOKEN en el .env."**
Añadirlos y ejecutar `php artisan config:clear`.

**Un flag nuevo no aparece en el portal.**
Tiene que ejecutarse el código que lo usa (abrir esa pantalla). Si la aplicación está pendiente, aparece al
aprobarla. Con `php artisan flags:status` se ve si el sistema llega al portal.

**No veo el botón Editar en un flag.**
Tu rol no puede cambiar ese ambiente (ver [sección 3](#3-usuarios-y-permisos-del-portal)).

**No veo "Nueva aplicación".**
Solo Admin y Developer pueden crear aplicaciones.
