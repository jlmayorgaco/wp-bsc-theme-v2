# PERF03 · Paginar antes de leer y descifrar mensajes — evidencia de aceptación

Base `adbe28f` (MVP2), ejecutor sonnet-perf03. MySQL 8 desechable en Docker (127.0.0.1:33406), datos sintéticos, sin red externa, sin credenciales reales. Cada ejecución usa un prefijo de tablas propio y lo borra al terminar.

## Hallazgo inicial (antes del cambio)
`InboxReader::threads()` leía todos los hilos del equipo y descifraba la vista previa de cada uno; `InboxQueries::list()` filtraba, ordenaba y cortaba la página en PHP, y la búsqueda de texto miraba la vista previa ya descifrada.

Medición con 2.000 hilos y 10.000 mensajes cifrados (`PERF03_MEDIR=1`, mismo arnés antes y después; consultas del lector y descifrados por página de 50):

| Caso | Antes: consultas / descifrados | Después: consultas / descifrados |
|---|---|---|
| A. primera página, sin filtros | 1 / **2000** | 1 / **50** |
| B. búsqueda «contacto feed» (51 coincidencias), página 1 | 1 / 2000 | 1 / 50 |
| C. canal whatsapp + estado waiting | 1 / 2000 | 1 / 50 |
| D. segunda página por cursor | 1 / 2000 | 1 / 50 |

Lo que no se midió: tiempo en milisegundos (solo conteos); la consulta de ventanas y nombres de SEC03 va con dobles de una llamada por página en la prueba.

## Qué cambia
- `InboxReader::threads()` recibe una página opcional (`limit`, `channel`, `state`, `mine`, `query`, `assign`, `after`). Con ella aplica equipo, cuentas, canal, estado, responsable/visibilidad y búsqueda **en SQL**, ordena (espera ascendente, luego actividad descendente, ID como desempate) y aplica la clave del cursor. Trae `limit + 1` hilos con una sola consulta (dos ramas `UNION ALL` con índices `team_queue` y `team_recent`, unidas a la vista previa y al recuento solo para esa página). Solo se descifran las vistas previas de los primeros `limit`; la fila adicional solo prueba que hay otra página. Sin página (uso heredado: OPS07, pilot) el comportamiento anterior no cambia.
- `InboxQueries::list()` envía esa página como 4.º argumento del cierre `threads`. Conserva las mismas reglas en PHP, así que un lector que ignore la página (dobles de IN03 y HTTP02) da el mismo resultado. Se conserva la proyección de `owner` y `window` de SEC03 (`enrich()`, una consulta de ventanas y una de nombres por página).
- `Module.php`: una edición de una línea para que el cierre `threads` reenvíe la página (`self::reader( $user )->threads( $team, $user, $id, null, $page )`).
- Búsqueda: ahora solo por el nombre visible del contacto («Contacto» + 8 primeros caracteres del identificador). **Ya no busca en el texto de los mensajes.** Es un cambio intencionado de comportamiento (la ficha pide no indexar texto privado); `%` y `_` del usuario se toman literales.
- Recuento `unread`: además de `author='customer'` excluye entregas internas y `kind` note/event. Verificado con una nota guardada con autor de cliente (dato defectuoso).
- Contrato: `docs/chat-bsc/contratos/InboxPage.yaml` (sin rutas nuevas; documenta orden, cursor, búsqueda y garantía de coste).

## Resultados (esperado → observado) · `bash tools/chat-test.sh PERF03`
| Criterio | Observado |
|---|---|
| Página de 50 descifra a lo sumo 50 vistas previas; coincidencia en posición 51 | Sí. Búsqueda con 51 coincidencias: página 1 con 50 filas y cursor, 50 descifrados; página 2 con la coincidencia 51 sola y sin cursor (≤ 1 descifrado). Una consulta del lector por página en todos los casos |
| Orden y recorrido completo | 6 combinaciones de filtros (equipo completo, canal+estado, solo propios, persona sin permiso de asignar con búsqueda) recorridas por cursor coinciden en contenido y orden con un oráculo calculado en PHP; páginas de 50 y de 7; sin duplicados |
| Empates | La semilla repite fechas de espera (7 valores) y de actividad (grupos de 10); el ID desempata y no hay duplicados ni saltos |
| Altas concurrentes | Entre dos páginas entra un hilo nuevo y otros dos suben de actividad: las páginas siguientes no repiten ninguna fila ya entregada; solo se omite lo que se movió por delante del cursor (como máximo una fila) |
| Cursor ajeno | Cursor de otro equipo, de otra persona, con otro canal, estado, búsqueda o «solo propios», o alterado: `InvalidArgumentException invalid_cursor` (HTTP 400 `invalid_request`). Otro equipo no ve hilos del equipo 1 |
| Recuento excluye notas | Hilo con 3 mensajes de cliente y una nota con autor de cliente: `unread` = 3 |
| Búsqueda de texto privado | «nota privada» no devuelve nada |
| Estado limpio e interrupción | La siembra se ejecuta dos veces y no duplica (2.000 hilos, 10.000 mensajes). Un cursor guardado reanuda con una instancia nueva de lector y consultas con el mismo resultado |
| Sin secretos ni datos personales | La evidencia solo contiene conteos; el texto sembrado es sintético |

## Comandos
- `bash tools/chat-test.sh PERF03 IN03 HTTP02 OPS07 SEC03 F03` → pasan 6 de 6.
- `bash tools/chat-test.sh F01 F02 F04 F09 QA03 QA04 QA07 DB03 DB05` → pasan.
- `WEB05` falla en el árbol compartido: «CommandInput: la pausa sigue siendo de Meta». Es del trabajo sin confirmar de SUP02 (`CommandInput.php`, `PauseChannel.php`), no de esta ficha: no toca el lector ni la lista. `BOL01` y `UX01` no tienen suite PHP.
- `node docs/chat-bsc/plan/tablero.cjs check` → validación correcta. `git diff --check` limpio en los archivos de PERF03. `php -l` correcto en `InboxReader.php`, `InboxQueries.php`, `Module.php` y `PERF03.php`.
- Para repetir la medición del «antes» sin cambiar el código: `PERF03_MEDIR=1` imprime solo las cifras; con el código anterior da 2000 descifrados por página.

## Límites sin verificar
- No se midió en la base real de la tienda ni con la cardinalidad de producción; el plan de ejecución (`EXPLAIN`) no se revisó, solo el coste en consultas y descifrados.
- Las dos ramas ordenan por `last_activity_at DESC, id ASC`, que no usa el índice `team_recent` en ambos sentidos; con miles de hilos por equipo es una ordenación de las filas del equipo sin descifrar nada. Si el equipo crece mucho, convendría un índice adaptado (fuera del alcance: DB05).
- La etiqueta (`tag`) y los pospuestos se aplican en SQL también en la página, pero el cierre de `Module` no pasa etiqueta; esa ruta solo la usa OPS07 en lecturas completas.
- La búsqueda por texto de mensajes ya no existe; si BSC la necesita deberá diseñarse un índice ciego aparte (no hay uno).
- No se ejecutó e2e de interfaz: esta ficha no toca la app.

## Reversión
Revertir `InboxReader.php` (volver a `threads( $team, $actor, $id, $tag )` con la consulta única), `InboxQueries::list()` (quitar el argumento de página y recuperar la búsqueda sobre la vista previa) y la línea de `Module.php`; `InboxPage.yaml` y `PERF03.php` se pueden borrar. No hay esquema ni datos nuevos, de modo que no hace falta migración inversa ni se pierde ningún mensaje ni clave de deduplicación.
