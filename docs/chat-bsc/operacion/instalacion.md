# Instalar y actualizar Chat BSC sin el mu-plugin local

Ficha OPS12. Vale para producción, staging y una copia limpia. El mu-plugin `wp-content/mu-plugins/bsc-chat-local.php` es solo
de la demostración en Local: no va a producción y nada de lo que sigue lo necesita. Este documento describe el procedimiento;
**no autoriza a ejecutarlo en producción**: eso lo decide el titular de BSC. Nunca se escribe aquí una clave, ni de ejemplo.

## 1. Qué hace falta

- El tema ya carga el módulo (`functions.php` incluye `plugins/*/index.php`). Con todo apagado no registra ganchos de operación.
- WooCommerce y Action Scheduler (viene con WooCommerce) activos.
- WP-CLI en el servidor y una copia de seguridad reciente de la base antes de instalar o actualizar.
- La clave de cifrado `BSC_CHAT_ENCRYPTION_KEY` definida (ver [secretos](secretos.md)). **Instalar nunca genera una clave.**

## 2. Banderas: dónde se definen y quién gana

Cada bandera `BSC_CHAT_*` se puede definir como **variable de entorno** del proceso o como **constante** en `wp-config.php`.
En producción lo normal son las constantes:

```php
define( 'BSC_CHAT_ENABLED', '1' );
define( 'BSC_CHAT_SUPERVISE', '1' );
```

Precedencia y validación (las aplica `Infrastructure/Configuration.php`):

1. Un origen vacío o ausente no cuenta.
2. Valores válidos: `1`/`true` y `0`/`false` (en constantes también `true`, `false`, `1`, `0` sin comillas). Cualquier otro es inválido.
3. Si solo hay uno, ese manda. Si hay entorno y constante con el **mismo** valor, ese valor.
4. Si hay entorno y constante con valores **distintos** (conflicto) o alguno es **inválido**, la bandera queda **apagada** y se avisa.
5. Sin ningún origen vale el valor por omisión (todas apagadas salvo `BSC_CHAT_SUPERVISE`, que por omisión está encendida).
6. Los ajustes de texto (cuentas de WhatsApp e Instagram, clave pública VAPID, tope diario de IA) siguen el mismo orden: entorno primero, constante después.

Efecto sobre el módulo: un valor inválido o en conflicto en `BSC_CHAT_SIMULATE` o `BSC_CHAT_SUPERVISE` **apaga el módulo entero**
(nunca pasa a un modo real por error). En las demás banderas solo se apaga esa función. El aviso sale en tres sitios, siempre con
el **nombre** de la bandera y nunca con su valor: aviso del administrador (solo `manage_options`), Herramientas → Salud del
sitio → «Chat BSC» y `wp bsc-chat status`. Los secretos y tokens no pasan por aquí: los resuelve `Secrets` (entorno, constante,
archivo fuera de la web).

## 3. Instalar (sitio nuevo)

```bash
wp bsc-chat status                                   # estado actual, solo lectura
wp bsc-chat install                                  # comprobación previa, solo lectura
wp bsc-chat install --yes --env=production --prefix=wp_    # aplica
```

- Sin `--yes` no se cambia nada. En producción el comando exige además `--env=production` y `--prefix=<prefijo>`; si no
  coinciden con el sitio, no aplica.
- Es **idempotente**: repetirlo no borra ni duplica. Las tablas existentes se verifican; las pendientes se crean.
- Permisos mínimos, solo si se piden: `--grants="administrator:bsc_chat_read,bsc_chat_reply"` (formato `rol:permiso,permiso;rol2:permiso`).
  Sin `--grants` no se concede nada. `migrate` nunca concede permisos.
- Al terminar verifica la clave con un valor sintético. Si falta, lo dice y el esquema queda listo, pero el chat no arranca.
- El DDL solo corre aquí (o en el botón de la sección 4). Ninguna petición pública, REST, cola ni arranque crea o altera tablas.
- Después de instalar: definir las banderas (sección 2) y programar el cron (sección 5).

## 4. Actualizar (sitio existente)

1. Copia de seguridad de la base.
2. Desplegar el tema (flujo de [DEPLOYMENT.md](../../../DEPLOYMENT.md)).
3. `wp bsc-chat status`: si hay migraciones pendientes se listan (`NNN:paso`). El chat sigue funcionando con la forma anterior.
4. `wp bsc-chat migrate --yes --env=production --prefix=wp_`.
5. Alternativa sin consola: con `BSC_CHAT_ENABLED` encendida y el esquema pendiente, quien tenga `manage_options` ve un aviso en
   wp-admin con el botón «Aplicar migración». El botón exige permiso y nonce; el aviso solo lee y nunca migra por sí solo.

Una migración usa un bloqueo de MySQL por base y prefijo. Si otra ejecución está en curso, el comando falla con
`migration_locked`, no cambia nada y se repite cuando la otra termine. Si se interrumpe a la mitad, repetirla la reanuda desde el
último paso anotado. Los datos (conversaciones, mensajes, permisos) no se tocan.

## 5. La cola sin el hack local

El mu-plugin local procesa la cola en `shutdown` tras cada petición del chat porque en Local no corre WP-Cron. **En producción no
hay equivalente y no debe haberlo.** La cola es Action Scheduler (grupo `bsc-chat`) y necesita un disparador fiable:

- Con tráfico normal WP-Cron la avanza, pero con poco tráfico o `DISABLE_WP_CRON` queda parada.
- Recomendado: cron del sistema cada minuto (el barrido del módulo corre cada 60 s):

```cron
* * * * * cd /ruta/al/sitio && wp action-scheduler run --group=bsc-chat --batches=1 --quiet
```

  Equivalente si no hay `wp action-scheduler`: `wp cron event run --due-now`, con `DISABLE_WP_CRON` en `true` en `wp-config.php`.
- Cómo se ve si está atrasada: `wp bsc-chat status` imprime «Cola: … vencidos=N · más viejo=S s» y una advertencia; Herramientas →
  Salud del sitio muestra «Chat BSC» en recomendado con el comando. Se considera atrasada si hay trabajos pendientes vencidos hace
  más de 5 minutos o el barrido periódico lleva más de 5 minutos sin ejecutarse.
- Los datos para otras pantallas salen de `Module::health()['queue']` (`scheduler`, `watchdog`, `overdue_jobs`, `oldest_overdue_s`, `late`, `wp_cron_disabled`).

## 6. Diagnóstico sin revelar valores

`wp bsc-chat status` y `--format=json` devuelven solo nombres, estados y conteos:

| Qué | Estados |
| --- | --- |
| Banderas | `on`, `off`, `default`, `invalid`, `conflict`, y el origen (`env`, `constant`, `both`, `default`) |
| Esquema | completo o incompleto y pasos pendientes |
| Clave | `ok`, `missing` (no hay clave ni datos), `lost` (falta con datos o testigo previos), `invalid`, `mismatch` (no es la de la instalación) |
| Cola | planificador, barrido (`running`, `scheduled`, `overdue`, `missing`), vencidos, antigüedad |

La tienda no depende de nada de esto: ante clave ausente, esquema a medias o cola parada el módulo no atiende, pero el checkout,
los pedidos y el inventario siguen igual. **No se regenera una clave sobre datos existentes.**

## 7. Respaldo y recuperación de la clave

- Guardar `BSC_CHAT_ENCRYPTION_KEY` en el gestor de contraseñas del titular, fuera del servidor, antes del primer dato real.
- Estado `lost` o `mismatch`: no instalar ni «arreglar» generando otra. Restaurar la clave original (la que dejó el testigo
  `bsc_chat_key_witness`) en el entorno o en `wp-config.php` y volver a ejecutar `wp bsc-chat status`: debe pasar a `ok`.
- Prueba de restauración (en copia desechable): cifrar un registro sintético, quitar la clave, comprobar `lost`, restaurarla y
  leer el registro. Está automatizada en `plugins/bsc-chat/tests/integration/OPS12.php`.

## 8. Detener y revertir

- **Detener sin perder la cola**: poner `BSC_CHAT_ENABLED` a `0` (o quitarla). El módulo no registra nada, los trabajos pendientes
  siguen en su tabla y Action Scheduler retira solo lo suyo una vez. Al encender de nuevo el barrido los vuelve a encolar.
- **Revertir una migración**: las migraciones de pasos son aditivas. Se restaura la copia de seguridad previa; no hay «deshacer»
  automático ni se borran tablas desde estos comandos.
- **Quitar el comando**: borrar `src/Admin/InstallCommand.php` no tumba la tienda (el arranque lo omite), pero deja sin instalador.

## 9. Pendiente del titular

Decidir el prefijo y entorno de producción, programar el cron del sistema, definir las banderas en `wp-config.php`, respaldar la
clave y autorizar la primera ejecución de `wp bsc-chat install --yes` con copia de la base. Nada de esto se ejecutó aquí.
