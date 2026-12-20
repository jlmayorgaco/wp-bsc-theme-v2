# SEC01 · Autorizar la bolsa en cada lectura y escritura

Base `1139530` (MVP2), árbol de trabajo compartido sin confirmar. Ejecutor: `sonnet-sec01`. Datos sintéticos, base MySQL desechable, sin red.

## Resultado inicial (antes del cambio)

- `bash tools/chat-test.sh QA07`: pasa. Reproduce QA07-H04: quien solo tiene `bsc_chat_read` y `bsc_chat_assign` lee `GET /threads/{id}/cart` de un hilo ajeno (200), porque `Routes.php` bajaba `Sales_quote` de `bsc_chat_sell` a `bsc_chat_read`.
- Una asesora sin titularidad recibía 403 con un hilo que existe y 404 con uno inexistente (QA07-H02): el ámbito del hilo se leía antes de comprobar el permiso.
- Un hilo sin carrito activo daba 404 (`SalesQueries::cart`): la interfaz recibe ese 404 en cada sondeo.

## Cambio

| Archivo | Cambio |
|---|---|
| `plugins/bsc-chat/src/Http/Routes.php` | Se quita la rebaja a lectura de `Sales_quote`: la bolsa exige `bsc_chat_sell` y ser la responsable vigente. Las cinco operaciones de la bolsa (`Sales_quote`, `_replace`, `_cancel`, `_link`, `_share`) convierten cualquier denegación de acceso (hilo inexistente, de otro equipo, sin permiso, sin titularidad) en el mismo `404 not_found`. La autorización corre en cada petición (y de nuevo dentro del comando de escritura, ya existente). Tras leer la bolsa se vuelve a autorizar: si el permiso o el titular cambiaron durante la carga, la respuesta se descarta. |
| `plugins/bsc-chat/src/Application/Sales/SalesQueries.php` (compartido) | Un hilo sin carrito activo devuelve 200 con bolsa vacía (`version` 0, `status` `draft`, sin líneas, subtotal 0) en vez de 404. |
| `plugins/bsc-chat/tests/integration/QA07.php` | La fila de hilo de las rutas de bolsa espera 404 uniforme; el sondeo H04 espera 404 para quien solo lee y asigna y para otra asesora; el doble de `WP_Error` gana `get_error_code()`; un gancho de prueba (`qa07_after_cart_read`) cambia permisos o titular justo después de leer la bolsa; QA07 suma los escenarios de `$GLOBALS['sec01_scenarios']` si existen. |
| `plugins/bsc-chat/tests/fixtures/privacy/matrix.json` (compartido) | `Sales_quote` sin `effective_capability` ni `finding`; `other` y `free` vacíos (regla de venta con titularidad). Se retira `QA07-H04` de `known_findings` (la suite lo exige al corregirse). |
| `plugins/bsc-chat/tests/integration/MVP01.php` (compartido) | La aserción que exigía el texto `'Sales_quote' === $operation ? 'bsc_chat_read'` ahora exige su ausencia y el descriptor con `bsc_chat_sell`. |
| `plugins/bsc-chat/tests/integration/SEC01.php` | Nueva suite: usa el arranque real de QA07 y añade cuatro escenarios, en ambos órdenes. |
| `plugins/bsc-chat/src/Http/InboxController.php` | Sin cambios: no interviene en la bolsa. |

## Criterios

| Criterio | Esperado | Observado |
|---|---|---|
| Solo lectura no consulta la bolsa, ni llamando directo a la ruta | 404, sin líneas ni importe | `sec01_sin_acceso`: lectura+asignar, vende sin ser responsable, supervisora, administradora, otra asesora, sin permisos y responsable sin venta; las cinco operaciones, con y sin ejecutar el comando: 404. Ninguna bolsa creada. |
| Identificador ajeno = identificador inexistente | Misma respuesta (código, estado, mensaje; solo cambia `request_id`) | Igual en cada caso anterior frente a un UUID inventado. |
| Responsable asignada lee su hilo; revocar durante la carga descarta la respuesta | 200 con bolsa; tras el cambio, 404 | `sec01_responsable`: 200 con bolsa vacía. `sec01_revalida_cada_peticion`: reasignar, retirar venta y cerrar sesión se notan en la petición siguiente. `sec01_revocada_durante_la_carga`: titular o permiso cambian justo tras leer la bolsa y la respuesta es 404, no 200. |
| Repetible desde estado limpio, sin duplicados ni datos personales | Escenarios independientes, sin residuos | Cada escenario parte de tablas vacías; se comprueba que no quedan filas ni tablas del prefijo; no hay datos reales en la evidencia. |

## Comandos y resultados

- `php -n -l` sobre `Routes.php`, `SalesQueries.php`, `SEC01.php`, `QA07.php`, `MVP01.php`: sin errores.
- `bash tools/chat-test.sh SEC01 QA07 MVP01 HTTP02 SALE01 F04 HTTP01`: pasaron 7 de 7.
- Mutaciones (se aplicaron a `Routes.php` y se restauró): sin `Sales_quote` en `CART_OPERATIONS` → falla la matriz de QA07 (403 en vez de 404); sin la reautorización tras la lectura → falla `sec01_revocada_durante_la_carga` (200 en vez de 404).
- `playwright test tests/e2e/smoke/bsc-chat-app06.spec.js --project=desktop` (con PHP 8.2 en el PATH; sin él los 15 primeros fallan con `spawnSync php ENOENT`, ajeno al cambio): 17 pasaron. La suite usa respuestas simuladas, así que no ejerce el servidor; no reescribió capturas.
- `node docs/chat-bsc/plan/tablero.cjs check`: validación correcta. `git diff --check` sobre los archivos del cambio: limpio.

## Límites sin verificar

- No hay una prueba con una bolsa cotizada con líneas reales: exige catálogo de WooCommerce. La denegación se comprueba por la ausencia de `lines` y `subtotal` en el error y por no dar acceso; el contenido con líneas queda para la integración con la tienda.
- El esquema `Cart` de `openapi.yaml` pide `version >= 1`; la bolsa vacía devuelve `version: 0` (el cliente la usa como `cart_version` inicial). Falta decidir si se baja el mínimo a 0 en el contrato. No se tocó `openapi.yaml` ni la app React.
- La reautorización posterior a la lectura cubre el instante entre leer la bolsa y responder; no hay bloqueo de base entre ambos.
- La parte cliente (descartar caché y respuesta del hilo obsoleto) corresponde a BOL01, la retirada visual a SEC04.

## Reversión

Restaurar `Routes.php` (volver a `$needs = 'Sales_quote' === $operation ? 'bsc_chat_read' : $capability`, quitar `CART_OPERATIONS`, el `try/catch` y la reautorización posterior a la lectura), `SalesQueries::cart` (404 sin carrito) y los tres archivos de prueba. No hay migraciones, claves de deduplicación ni datos persistidos nuevos.
