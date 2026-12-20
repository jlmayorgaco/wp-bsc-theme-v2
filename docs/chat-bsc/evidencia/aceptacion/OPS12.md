# OPS12 · Evidencia: instalar y actualizar sin depender del mu-plugin local

Base `ca1a34c` (rama MVP2), con los cambios locales de otras fichas sin confirmar. Ejecutor `sonnet-ops12`. Pruebas contra MySQL desechable de Docker (`bash tools/chat-test.sh OPS12`), doble de WordPress y de WP-CLI, sin red. No se tocó la base de bsc.local ni `wp-content/mu-plugins/`.

## Qué cambió

- `src/Infrastructure/Configuration.php` (nuevo): banderas `BSC_CHAT_*` desde entorno y constante de wp-config. Precedencia, validación estricta, conflicto o valor inválido = apagada. Diagnóstico sin valores.
- `src/Module.php` (ediciones puntuales): `flag()` delega en `Configuration`; los ajustes de texto (cuentas, VAPID, tope de IA, autonomía simulada, lista de canales) usan `Configuration::value`; nuevos `schema_status()`, `health()` y `key_health()`; `install()` también borra el transient del aviso.
- `src/Admin/InstallCommand.php` (nuevo): `wp bsc-chat install|migrate|status`, aviso de wp-admin con botón (permiso `manage_options` + nonce) y prueba de Salud del sitio.
- `bootstrap.php`: registra el comando y los avisos solo bajo WP-CLI o en el administrador, y contiene un fallo si falta el archivo.
- `docs/chat-bsc/operacion/instalacion.md` (nuevo): procedimiento, precedencia, cron del sistema, clave, reversión.

## Hallazgos de la auditoría

| Hallazgo | Antes | Ahora |
| --- | --- | --- |
| Banderas solo con `getenv` | una constante de wp-config no encendía nada | entorno > constante > omisión; probado con constantes y sin variables de entorno |
| Valor inválido | SIMULATE/SUPERVISE inválido apagaba el módulo sin aviso visible | sigue apagando (nunca pasa a modo real) y ahora se nombra en aviso, Salud del sitio y `status`; el conflicto entorno/constante también apaga |
| Nada llamaba a `install()` en producción | solo pruebas | comando WP-CLI y botón con nonce; ninguna petición pública hace DDL (contador de DDL en la prueba) |
| Cola atada al `shutdown` del mu-plugin | sin documentar | documentado el cron del sistema; `health()['queue']` y Salud del sitio marcan «atrasada» (vencidos > 5 min o barrido > 5 min) |

## Criterios

- Instalar dos veces y actualizar con bloqueo concurrente preserva datos y permisos: **cumple** (tablas y conteos de hilos, eventos, mensajes e identidades idénticos tras tres instalaciones y dos migraciones; con un segundo proceso reteniendo el bloqueo, `migrate` falla con `migration_locked` sin cambiar nada y, liberado, termina; solo el rol pedido recibe solo los permisos pedidos; `migrate` ignora `--grants`).
- Diagnóstico sin revelar valores y sin regenerar clave: **cumple** (estados `lost`, `mismatch`, `ok`; instalar sin clave termina en error y no crea clave ni cambia el testigo; ninguna salida de CLI, JSON, aviso o Salud contiene las claves ni sus 16 primeros caracteres; el módulo se detiene sin excepción y la tienda no depende de él).
- Copia limpia sin mu-plugins: **cumple en doble** (ningún `mu-plugins` entre los archivos incluidos; instalación desde cero; registro sintético cifrado, clave retirada, restaurada y leído; conflicto de ENABLED detiene el módulo, el trabajo vencido sigue en su tabla y al reanudar el barrido lo encola).

## Comandos y resultados

- `bash tools/chat-test.sh OPS12` → Pasaron 1 de 1 (antes de implementar: `Configuration` y `InstallCommand` no existían, la prueba no pasa).
- `bash tools/chat-test.sh F01 DB01 OPS03 DB05 SEC02 QA07 ADM20` → pasan (QA07 falló una vez al ejecutarse en paralelo con otras suites sobre la misma base y pasó sola; no toca esta ficha).
- `bash tools/chat-test.sh IA25 ADM19 WEB05 OPS07 OPS04 OPS05 SEC02 ADM20` → 8 de 8.
- `php -l` de los cuatro archivos PHP, `node docs/chat-bsc/plan/tablero.cjs check`: correctos. `git diff --check` sin errores propios (solo avisos de fin de línea de archivos ajenos).

## Límites sin verificar

- WP-CLI, `admin-post.php`, Site Health y Action Scheduler reales: se probaron contra dobles; falta un ensayo en un WordPress real de staging.
- `wp action-scheduler run` y el cron del sistema: documentados, no ejecutados. El atraso de cola se mide con la tabla propia y `as_next_scheduled_action`.
- Concurrencia real de dos procesos PHP: se simuló con una segunda conexión que retiene el bloqueo de MySQL.
- `health()` ejecuta una consulta de cola y puede escribir el testigo de clave si es la primera lectura válida (comportamiento ya existente de `crypto()`).

## Reversión

Borrar `Configuration.php` e `InstallCommand.php`, deshacer las ediciones puntuales de `Module.php` y `bootstrap.php` (`flag()` vuelve a `getenv`) y la prueba y los dos documentos. No hay migraciones nuevas ni datos que revertir.
