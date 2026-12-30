# ADM13 · Auditoría y privacidad desde la interfaz

Ejecutor: sonnet-ADM13. Rama `MVP2`. Sin Git que cambie estado, sin red. No se tocaron `Module.php`, `Routes.php`, `Menu.php`, `Assets.php`, `generated/copy.php`, tablero, `backlog.json` ni `estado.json`.

## Qué se construyó

- `AuditQueries` (Application): lista del registro con filtros (persona, entidad, acción, fechas) y cursor; revisar, exportar, bajar y borrar los datos de una clienta **delegando en `Retention` (OPS02)**, que ya cubre mensajes, rutina, perfil de piel y sombra (ADM19).
- Lista: solo lectura, lista cerrada de campos, motivo como código (el `c12` de motivos antiguos sale `c#`), permiso `bsc_chat_configure` o `bsc_chat_privacy`.
- Privacidad: exige `bsc_chat_privacy`. Cada operación confirma primero su fila de auditoría en transacción propia y solo después lee o borra. La auditoría no guarda correo ni nombre, solo quién, cuándo, qué y un `ref` de solicitud.
- Borrado: texto `BORRAR <correo>` + `version` (huella de lo revisado; si cambió, 409) + `Idempotency-Key`. La idempotencia se resuelve con la propia auditoría bajo el bloqueo del equipo (la segunda fila `erase.requested` se descubre y se revierte).
- Exportación: bóveda temporal de 15 min, entrega única a quien la pidió, se borra; la clase no depende de canales, colas ni correo.
- Pantalla `Ajustes › Auditoría y privacidad` con estados: carga, vacío, error recuperable, éxito, sesión vencida y permiso retirado. Solo `textContent`.

## Archivos (todos nuevos; nada existente modificado)

| Archivo | Papel |
|---|---|
| `plugins/bsc-chat/src/Application/Operations/AuditQueries.php` | Caso de uso. |
| `plugins/bsc-chat/routes/audit.php` | 5 descriptores F09 sin `handler`: `Audit_list`, `Audit_review`, `Audit_export`, `Audit_download`, `Audit_erase`. |
| `plugins/bsc-chat/screens/privacy.php`, `views/privacy.php` | Descriptor y vista. |
| `plugins/bsc-chat/assets/js/privacy.js` | UI. |
| `sass/plugins/bsc-chat/assets/css/privacy.scss` + `assets/css/privacy.css(.map)` | Estilos (compilado solo este archivo). |
| `plugins/bsc-chat/tests/integration/ADM13.php` | Prueba PHP con MySQL desechable (nuevo, anotado). |
| `tests/e2e/smoke/bsc-chat-adm13.spec.js` | Playwright. |
| `docs/chat-bsc/contratos/ADM13.yaml` | Contrato OpenAPI 3.1. |
| `docs/chat-bsc/evidencia/ADM13-capturas/` | 4 capturas sintéticas (1366 y 390: registro+privacidad, diálogo de borrado). |

## Comandos y resultados

- `bash tools/chat-test.sh ADM13 OPS02 F09 F03` → Pasaron 4 de 4.
- `bash tools/chat-test.sh` (completa) → Pasaron 100 de 100.
- Playwright `bsc-chat-adm13.spec.js --workers=1 --retries=0` (BSC_PHP 8.2.27; mobile, tablet, desktop): 66 passed.
- `npm run lint:js`, `lint:inline-styles`, `lint:scss`, `lint:scss-quality`, stylelint del scss → limpios.
- `npm run lint:css-build` falla por `plugins/talleres/*.css` sin entrypoint Sass: previo y ajeno a este ticket.
- PHPCS (`phpcs.xml.dist`) sobre los 4 PHP de producción → limpio. El archivo de prueba no es analizado por la configuración.
- PHPStan sobre `AuditQueries.php` → No errors.
- LF: 0 CR en todos los archivos.

## Cobertura

PHP: permisos de lectura; 130 filas en 3 páginas con cursor sin repetidos ni huecos; cada filtro y combinados, prefijo solo hasta el punto, fechas con `from` incluido y `to` excluido; 16 entradas inválidas rechazadas; aislamiento por equipo; lista sin correo, hilo ni claves; motivo con correo omitido; `c12`→`c#`; nombre con salto de línea; lector de nombres caído; revisión sin valores; correo ausente de la tabla; la fila `*.requested` es visible **desde otra conexión** cuando el almacén lee o borra; sin auditoría no se lee ni borra; exportación: una entrega, otra persona/equipo no la baja ni la destruye, caduca a los 15 min (14:59 sirve, 15:00 no), purga, defensa si la bóveda no respeta el vencimiento; borrado: confirmaciones erróneas, versión vieja → conflicto auditado sin borrar, éxito en orden requested→done, repetición sin borrar ni auditar, clave en mayúsculas, misma clave de otra persona = otra solicitud, fallo → `erase.failed` y `request_unfinished`, lotes y tope de 20.

Mutaciones comprobadas (cada una rompe la suite y se revirtió): quitar `export.requested`, quitar `erase.done`, saltar la versión, quitar la caducidad, no borrar tras entregar, quitar la detección de duplicado, cambiar `c#`, quitar el permiso de lectura, quitar el de privacidad.

Playwright: filtros (Bogotá→UTC), inválidos sin llamada, cursor, carga/error/reintento, vacío, sin permiso (bloque ausente) y servidor que lo retira, revisar→exportar→descargar una vez, exportación vencida, diálogo (texto, Escape, foco), doble clic, reintento con la misma clave, 409, permiso retirado en acción, 403/401 de lectura, HTML como texto, teclado, contraste ≥ 4,5:1, sin estilos en línea, sin desbordamiento, objetivos de 44 px, sin correo en URL ni almacenamiento.

## Desviaciones y límites

- **No escribí la prueba en rojo antes del código**: el caso de uso se escribió primero. Compensé con las mutaciones de arriba.
- La prueba PHP usa un doble de `PrivacyStore` (como OPS02), no el `PrivacyStore` real con todas sus tablas; la concurrencia de dos solicitudes simultáneas con la misma clave no se probó con hilos (la segunda fila se detecta en secuencia, bajo el mismo bloqueo).
- La captura inicial mostraba la frase del diálogo en columna estrecha en móvil; se corrigió y se regeneraron las capturas.
- Hoy los almacenes de configuración (asistente, autonomía, guías, conocimiento) **no escriben en `bsc_chat_changes`**: solo se auditan canales, hilos, mensajes, bolsa, envíos y ficha de clienta. «Buscar una acción de configuración» mostrará solo lo que se registre. La opción «Configuración» filtra por el prefijo `config`; esos almacenes deberán añadir `Change('config.<área>', …)`.
- La pantalla pide `bsc_chat_configure` (un descriptor admite una sola capacidad): quien solo tenga `bsc_chat_privacy` no la ve en el menú.
- Pruebas sin ejecutar: WordPress real, controlador REST real, lector de pantalla, WebKit.

## Riesgo y reversión

Riesgo bajo mientras no se conecte: todo es nuevo y las rutas no tienen `handler`. Al conectarse, el borrado es destructivo; lo protegen permiso, confirmación escrita, versión e idempotencia. Reversión: borrar los archivos listados; no hay migración ni tablas nuevas.

## Plan de conexión (coordinador)

1. **Lector SQL** (hoy es el cierre `$search` de `tests/integration/ADM13.php`): moverlo a `AuditStore::search( int $team, array $filter, ?int $before, int $limit )` (misma conexión que `UnitOfWork`; `ORDER BY change_id DESC`, filtros `actor_id`, `entity`/`reason` exacto o `LIKE 'x.%'` con escape, `ref_id`, `recorded_at >= from`/`< to`). Conviene un índice `(team_id, actor_id, change_id)` si el registro crece.
2. **Bóveda temporal** `put/get/forget/purge`: p. ej. archivo cifrado con `Encryption` fuera de la raíz web o transient cifrado, con vencimiento; `purge` colgado de `periodic()` llamando `AuditQueries::purge_expired()`.
3. **Controlador** `BSC\Chat\Http\AuditController` con `Routes::bind()` para las 5 operaciones. Construir `new AuditQueries( AuditStore, UnitOfWork, Retention, Clock, $search, $vault, $nombres )` con `Module::retention()`. Pasar `new Actor( $user, $team, $caps )` con `bsc_chat_configure`/`bsc_chat_privacy` verificadas. `Audit_erase` toma la clave de la cabecera `Idempotency-Key` (400 si falta).
4. **No** envolver `Audit_export`, `Audit_download` ni `Audit_erase` en `RequestGuard::command()` (abre transacción; impediría confirmar la auditoría antes de actuar y chocaría con `PrivacyStore::erase`, que usa `run`).
5. Mapa de errores: `forbidden`→403; `invalid_request`, `confirmation_mismatch`→400; `version_conflict`, `request_unfinished`→409; `export_expired`→410; `export_too_large`→422; `RuntimeException('erase_failed')`→500; fallo de auditoría→503.
6. Nombres de personas: cierre `fn( list<int> ): array<int,string>` con `get_users`/`display_name`.
7. Pantalla: `Screens` ya descubre `screens/privacy.php`; la vista usa `current_user_can('bsc_chat_privacy')`.
8. `generated/copy.php` no aplica: los textos están en la vista y el JS.

## Ronda 2 (corrección tras la revisión especializada)

**Orden real.** Primero se escribieron las pruebas en `tests/integration/ADM13.php` con la bóveda y el constructor aún antiguos y se ejecutó `bash tools/chat-test.sh ADM13`. Salió en rojo, con estos fallos antes de tocar el código de producción: `borrado_por_lotes` (obtenido `["done",1000]`, esperado `["partial",1000]`), `misma_clave_otra_carga` (obtenido `ok`, esperado `idempotency_mismatch`), `busqueda_falla_cerrado` (obtenido `ok`, esperado `runtime:audit_unavailable`), `registro_oculta_y_enmascara` (el `ref` del hilo salía a la vista) y `clienta_con_muchos_datos` (`operation_rejected`). Después se implementó hasta ponerlas en verde. No se repitió la tanda de mutaciones de la ronda 1.

### Qué cambió, por punto

1. **Clave ligada a la carga.** El motivo de la fila queda `erase.requested.<huella>`: huella HMAC (cierre `$fingerprint`, con la clave del sitio) de `erase|correo normalizado|version`, 16 hex. La misma clave con otro correo o versión responde 409 `idempotency_mismatch`, revierte su fila y no borra. En el registro el sufijo se oculta (`erase.requested`) y el filtro `erase.requested` lo encuentra por prefijo.
2. **Lotes.** Si tras `MAX_ERASE_BATCHES` la última vuelta llenó la página se guarda `erase.partial` y se responde `{state:'partial', removed}`; nunca `done`. Con otra clave se continúa. Repetir la clave de un parcial devuelve `partial` sin borrar. `borrado_por_lotes` comprueba el estado final y la continuación.
3. **Falla cerrado.** Toda lectura de duplicados pasa por `find()`: si la búsqueda lanza (o el lector convierte `last_error` en excepción), `RuntimeException('audit_unavailable')`, la fila se revierte y no se borra (503). La lista también falla con un error claro. Prueba con dos conexiones reales (`dos_conexiones_misma_clave`): B llega con la fila de A sin confirmar y recibe `resource_lock_timeout` tras esperar el bloqueo del equipo; con A confirmada ve el resultado y no borra; con A borrando, B recibe `request_unfinished` y no hay segundo borrado.
4. **Bóveda con contrato** (en la documentación de `AuditQueries` y en `ADM13.yaml`): `put(token, team, actor, payload, expires)`, `take(token, team, actor, now): ?string` atómico, `purge(now)`. `AuditQueries` usa `take`, ya no `get`+`forget`. Doble de prueba fiel (borra al tomar, no destruye lo ajeno) y prueba `descargas_a_la_vez`: la segunda descarga llega mientras la primera audita y recibe `export_expired`; un solo acceso registrado.
5. **Clientas con muchos datos.** La versión es un hash en streaming de identificadores y su número, sin guardar filas, hasta 1000 páginas (`SNAPSHOT_PAGES`). Si hay más, `truncated: true` y la pantalla lo explica. El borrado no depende de ese tope. Probado con 15 000 y 60 000 filas: se revisan y se pueden borrar; la exportación se rechaza con `export_too_large` (422, mensaje claro que remite a la herramienta de WordPress).
6. **500 coherente.** Tras un 500 o red caída la pantalla cierra el diálogo, vuelve a revisar y avisa «El borrado pudo quedar a medias»; la clave siguiente es nueva. Un 503 conserva la clave. El contrato dice lo mismo. Playwright: `un 500 al borrar…` comprueba dos claves distintas.
7. **Registro.** El filtro `action` rechaza 400 los patrones `c\d+` (`c12`, `c12.skin`, `skin.c7`); `cc12` pasa. Las filas de entidad `thread` salen con `ref: null`.
8. **Documentado.** La versión mira identificadores, no contenido (docblock de clase y `ADM13.yaml`); prueba `version_de_identificadores`.

### Verificación

- `bash tools/chat-test.sh ADM13 OPS02 F09 F03` → Pasaron 4 de 4. Suite completa → Pasaron 101 de 101.
- Playwright `bsc-chat-adm13.spec.js --workers=1 --retries=0`: 69 pasaron, 3 omitidas (capturas, sin `BSC_ADM13_SHOTS`). Nuevas: 500 con clave nueva, borrado parcial; ajustada la del 503.
- PHPCS (`phpcs.xml.dist`) limpio en `AuditQueries.php` y `routes/audit.php`; PHPStan sin errores (`--memory-limit=1G`); `lint:encoding`, `lint:inline-styles`, `lint:js`, `lint:scss`, `lint:scss-quality`, `lint:php` limpios; LF verificado (0 CR) en los archivos tocados.

### Archivos tocados en la ronda 2

`src/Application/Operations/AuditQueries.php`, `routes/audit.php` (solo comentario del mapa de errores), `assets/js/privacy.js`, `tests/integration/ADM13.php`, `tests/e2e/smoke/bsc-chat-adm13.spec.js`, `docs/chat-bsc/contratos/ADM13.yaml`, este archivo. No cambian vista, SCSS ni CSS.

### Plan de conexión corregido (sustituye los puntos 2, 3 y 5 de arriba)

- **Constructor:** `new AuditQueries( AuditStore, UnitOfWork, Retention, Clock, $search, $vault{put,take,purge}, $fingerprint, $nombres )`. `$fingerprint = fn( string $d ): string => hash_hmac( 'sha256', $d, wp_salt( 'auth' ) )`.
- **Bóveda:** tabla propia o archivo cifrado con `Encryption` (nunca en claro), fuera de la raíz web; `take` = `DELETE … WHERE token AND team_id AND actor_id AND expires_at > now` y devolver el contenido solo si filas afectadas = 1 (leer y borrar en la misma transacción, o `DELETE` con lectura previa bajo `FOR UPDATE`); `purge` desde `periodic()` llamando `purge_expired()`.
- **Unicidad en `AuditStore`:** hoy depende de `GET_LOCK('changes:<team>')` (3 s) para ver las filas ajenas; supuesto: el bloqueo es por equipo y solo lo toma `append`. Proponer un índice único `(team_id, entity, ref_id, reason)` o una tabla de claves de idempotencia para que no dependa del bloqueo. Con la huella en `reason` el índice distingue cargas distintas con la misma clave.
- **Mapa de errores:** `forbidden`→403; `invalid_request`, `confirmation_mismatch`→400; `version_conflict`, `request_unfinished`, `idempotency_mismatch`→409; `export_expired`→410; `export_too_large`→422; `erase_failed`→500; `audit_unavailable` y `resource_lock_timeout`→503 (añadir a `Routes`; no escribió ni borró nada).

## Integración del coordinador

**Revisión especializada.**
- **Ronda 1:** CORREGIR. Hallazgos:
  - la clave de borrado no estaba ligada a la carga;
  - al alcanzar el tope de lotes se marcaba `done` aunque quedaran datos;
  - la detección de duplicados fallaba en abierto;
  - la descarga no era atómica;
  - las clientas grandes no se podían borrar;
  - el 500 era incoherente;
  - se podía rodear el `c#`;
  - la versión solo miraba identificadores.
- **Ronda 2:** se aplicaron los ocho puntos tal como se pidieron. Como no queda ningún hallazgo medio ni alto, el coordinador cierra sin otra ronda y lo deja registrado aquí.
- Las rutas siguen sin handler y la pantalla se descubre sin ruta, igual que en ADM06, ADM14 y OPS06. Se conectan en un mismo commit junto con:
  - el SQL de `AuditStore::search`;
  - la bóveda de producción: cifrado con `Encryption`, fuera de la raíz web, `take` atómico y purga en `periodic()`;
  - los errores `idempotency_mismatch`, `audit_unavailable` y `resource_lock_timeout` en `Errors`/`Routes`;
  - el índice único propuesto en `AuditStore`.
- La pantalla pide `configure`. Quien solo tiene `privacy` no la ve. Es una postura conservadora y aceptada.
