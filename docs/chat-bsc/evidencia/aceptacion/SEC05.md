# SEC05 · Privacidad de suscripciones y permisos de administración

Base `eb9ae4c` (MVP2), árbol compartido sin confirmar (HEAD al cierre `aa86b63`). Ejecutor: `sonnet-sec05`. Datos sintéticos, base MySQL desechable (Docker), sin red, sin credenciales. Valores centinela (`CENTINELA-…`, `ANTIGUO-…`) solo en pruebas.

## Resultado inicial

- `bash tools/chat-test.sh QA07`: pasa con los hallazgos abiertos. **QA07-H01**: `notify_subs.endpoint`, `client_key` y `auth_key` guardan el extremo y las claves push en claro. **QA07-H02**: `Routes::prepare` valida cuerpo y consulta y resuelve el ámbito del hilo antes de comprobar el permiso (403 con hilo existente, 404 con inexistente; 400 o 403 según el cuerpo).
- `AssistantController`: las cuatro rutas (`Assistant_get/_save/_simulate/_publish`) ya declaraban `bsc_chat_configure`; no había prueba específica con cuerpo inválido.

## Cambio

| Archivo | Cambio |
|---|---|
| `src/Infrastructure/Db/NotifyStore.php` | `subscribe()` guarda el extremo, la clave pública y el secreto de autenticación en un solo sobre cifrado (`Encryption::encrypt`, contexto `notify:<persona>`) en `notify_subs.secret`; las tres columnas en claro quedan vacías; `endpoint_hash` (sha256 del extremo) sigue siendo la clave de búsqueda y de baja. `endpoints()` descifra solo para enviar; un sobre ilegible se omite. Filas anteriores: se leen y se cifran en el acto, o con `protect_legacy()` (por lotes, reanudable, condicionada a `secret IS NULL`). `delete_user()` y `subscribers()` para borrar por persona. Sin `Encryption` o sin la columna nunca se guarda en claro: `notify_encryption_unavailable` / `notify_schema_pending`. |
| `migrations/023_notify_subs_secret.php` (nuevo) | Paso DB05 `notify_subs_secret`: `secret MEDIUMTEXT NULL`. Aditivo y compatible hacia atrás. |
| `src/Http/RequestGuard.php`, `src/Admin/TeamPolicy.php` (compartido) | `RequestGuard::require_capability()` sobre el nuevo `TeamPolicy::holds()` (misma fuente de permisos que `allows`, sin objeto). |
| `src/Http/Routes.php` | `prepare()` exige la capacidad de la ruta justo tras autenticar, antes de validar cuerpo, consulta o resolver el ámbito: la denegación es igual con hilo real o inexistente y con cuerpo válido o inválido. La bolsa conserva su 404 uniforme (SEC01). |
| `src/Module.php` (compartido, ediciones pequeñas) | `NotifyStore` recibe `self::encryption()`; el mantenimiento (`purge_unavailable`) llama a `protect_legacy()` y a `forget_removed_accounts()` (borra dispositivos de cuentas que ya no existen); `install()` llama a `protect_legacy()`; `capability_health()` y la clave `capabilities` de `health()` (F5). |
| `docs/chat-bsc/operacion/capacidades.md` (nuevo) | Mapa rol→capacidades versionado (fuente: `matrix.json`) y cómo lo comprueba la salud. |
| `tests/integration/QA07.php`, `tests/fixtures/privacy/matrix.json` | Se retiran QA07-H01 y QA07-H02 de `known_findings` (la suite exige que no vuelvan); la prueba de equipos espera 403 sin capacidad y 404 con ella (uniforme con un hilo inventado). |
| `tests/integration/SEC05.php` (nuevo) | Cinco escenarios sobre el arranque real de QA07, en ambos órdenes. |
| `tests/integration/DB05.php`, `tests/integration/OPS07.php` (compartidos) | DB05: el registro y los pasos pendientes incluyen `023:notify_subs_secret`. OPS07: los `NotifyStore` que suscriben reciben un `Encryption` de prueba. |

`NotifyController.php` y `AssistantController.php`: sin cambios (el controlador de avisos solo usa el almacén; el del asistente ya exigía `configure`).

## Criterios

| Criterio | Esperado | Observado |
|---|---|---|
| Sin capacidad: GET real e inexistente, POST de conocimiento válido e inválido | Misma denegación; el permiso precede a la validación y a la resolución | `sec05_permiso_antes_que_objeto`: clienta y usuaria sin capacidades, con y sin ejecutar el comando: 403 idéntico (código, estado, mensaje, datos salvo `request_id`). Quien tiene permiso lee su hilo (200) y un inexistente da 404. Sin sesión, 401 igual. |
| Asistente exige configurar | 403 con cualquier cuerpo | `sec05_asistente_exige_configurar`: asesora, supervisora, «todas menos configurar» y clienta: 403 idéntico con cuerpo válido e inválido en las cuatro rutas; la administradora entra. |
| Perfil sin acceso: misma respuesta en objeto ausente y existente | Idéntica | Ver arriba. Un hilo de otro equipo: 403 sin capacidad, 404 con ella, igual al de un identificador inventado (`equipos` de QA07). |
| Rotar sin perder suscripción propia | Una fila por dispositivo; alta repetida no duplica | `sec05_suscripcion_cifrada`: un alta, un alta repetida con otra llave y la misma petición repetida dejan una fila; la dueña recupera su extremo. |
| Revocada no vuelve por reintento | Tras la baja, repetir la petición no la revive | Baja propia (la ajena no borra); repetir el alta con la misma `Idempotency-Key` devuelve el recibo y no escribe (0 filas); un alta nueva voluntaria sí queda. |
| Almacenamiento y registros sin valores centinela | Ninguna columna ni el registro de errores contienen extremo ni claves | `endpoint`, `client_key`, `auth_key` vacías; `secret` empieza por `v1.`; ni `CENTINELA-*` ni `fcm.googleapis.com` en el volcado de la tabla; el `error_log` capturado durante el escenario no los contiene. El sobre copiado a otra persona no se abre. |
| Filas anteriores, repetición e interrupción | Se cifran sin perder ni repetir | `sec05_migracion_y_sin_clave`: filas en claro → leer una la cifra; `protect_legacy()` cifra el resto (1) y repetirlo da 0; lote parcial de 1; conteos intactos; sobre alterado se omite; sin `Encryption` el alta lanza un código fijo y no deja fila. |
| Borrado por persona | Sus dispositivos se van; los ajenos no | `delete_user()` borra 1 y deja el de otra persona; `forget_removed_accounts()` solo toca cuentas inexistentes. |
| F5: mapa de capacidades | Versionado y comprobado por la salud | `capacidades.md` + `matrix.json`; `Module::capability_health()` (estado `ok`/`missing`/`unknown`, lista de capacidades sin rol). La prueba exige que la guía nombre las diez capacidades. |

## Comandos y resultados

- `php -l` de cada PHP tocado: sin errores. `git diff --check`: limpio. `node docs/chat-bsc/plan/tablero.cjs check`: validación correcta.
- `bash tools/chat-test.sh SEC05 QA07 SEC01 HTTP01 HTTP02 F04 ADM12 F03 F01 WEB05 OPS07 DB05`: 12 de 12. (`ADM14` no tiene suite propia.)
- Suite completa `bash tools/chat-test.sh`: 163 de 170. Fallan `ADM21`, `APP01`–`APP05` y `F09`, todas por el arranque del módulo en modo apagado / entrada de menú, que no toca esta ficha: con HEAD limpio más mis archivos (sin las ediciones sin confirmar de otros en `Module.php`, `bootstrap.php`, `Configuration.php`) `ADM21` y `F09` pasan; `APP01` falla en un worktree por falta de `esbuild`. No las he podido atribuir con certeza a ninguna otra ficha concreta.

## Límites sin verificar

- No se ejecutó contra una base de producción ni contra un servicio push real; no se envió ningún aviso.
- La migración 023 se aplica con `wp bsc-chat install/migrate` (explícito). Hasta entonces las altas nuevas se rechazan con `notify_schema_pending` (nunca en claro) y las suscripciones existentes siguen funcionando.
- Con capacidad pero sin ser la responsable de un hilo, la respuesta sigue siendo 403 (con hilo inexistente, 404): no se extendió el 404 uniforme de la bolsa a todas las rutas de hilo porque cambiaría la respuesta de reasignación y de sesión cerrada que ya usa la interfaz (`api.js` distingue 403 de 404) y requeriría reescribir una docena de aserciones de QA07 (`hilos`, `llaves`, `retiro`). Queda como decisión del titular. Quien no tiene ninguna capacidad sí recibe respuesta idéntica.
- `capability_health()` no sabe si una capacidad está en el rol correcto, solo si algún rol la tiene. No se tocaron los roles de bsc.local.
- No se cableó el aviso de la salud en `InstallCommand::site_health()` (archivo de OPS12): `Module::health()['capabilities']` ya lo expone.

## Reversión

Devolver los archivos al estado anterior. Antes de volver al código anterior, las filas con sobre tienen vacías las columnas en claro: el código anterior no podría enviar a esos dispositivos hasta que cada persona se vuelva a suscribir. No se borra ninguna fila, columna ni clave de deduplicación (`endpoint_hash`); `secret` puede quedarse. Quitar `023_notify_subs_secret.php` solo si ninguna fila tiene `secret`.
