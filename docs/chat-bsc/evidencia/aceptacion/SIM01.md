# SIM01 · Aislar un mundo de ensayo por ejecución

Base `1139530` (rama MVP2), ejecutor `sonnet-sim01`. Datos inventados; sin red, sin credenciales, sin tocar `bsc.local`.

## Estado inicial

No existía ninguna ejecución de ensayo: ni `Run`, ni almacén, ni mundo. Había piezas sueltas que se reutilizaron: puerto `Clock` y `FixedClock` (F02), `Meta\Transport` con solicitud inyectada (META02), `SimulatedAssistant` y `Notify\Mail` con entrega inyectada. El campo de pruebas actual (`PlaygroundController`, ruta `Playground_*`) no se tocó.

## Qué se añadió

| Archivo | Papel |
|---|---|
| `src/Ports/SimulationStore.php` | Puerto de almacenamiento por `run_id` (create, find, restart, append, settle, events, delete, sweep). |
| `src/Application/Simulation/Run.php` | La ejecución: ámbito, `run_id` opaco, generación, caducidad, comandos idempotentes, callbacks sellados, semilla. Sin WordPress. |
| `src/Infrastructure/Simulation/World.php` | `World::factory()` construye los nueve adaptadores falsos; `World::memory_store()` es el almacén en memoria. |
| `tests/integration/SIM01.php` | Prueba que arranca el camino real (Run + World + almacén) con `FixedClock`. |

No se modificó ningún archivo compartido (`Module.php`, `Routes.php`). Tampoco se crearon rutas REST: eso es SIM02. El camino queda **conectado como biblioteca**, no a una ruta; SIM02 es quien la expone.

## Cómo cumple cada criterio

1. **Contexto separado y ámbito antes de servicios.** `Run::start()` valida sitio, actor, semilla, zona y vida con datos simples y genera el `run_id` (`sim_` + 128 bits aleatorios, no derivado de la semilla) antes de llamar a la fábrica. La fábrica solo recibe `run_id, site, actor, seed, timezone, generation, start, now`: ninguna credencial.
2. **Mismos IDs, jamás comparten eventos.** Todo se indexa por `run_id`; cada ejecución y generación obtiene instancias propias de los nueve adaptadores. Dos ejecuciones con el pedido 1001 y el canal `whatsapp` tienen eventos, pedidos y bandejas separados. **Reiniciar** (`restart()`) sube la generación con comparación atómica, borra eventos, devuelve la hora inicial y la misma semilla; los callbacks de la generación anterior y los manejadores viejos se rechazan.
3. **Sin adaptador falso, aborta antes de arrancar.** Faltan huecos, huecos sin declarar `simulated: true`, sin contador, desconocidos, reloj sin `set`, adaptador no objeto, fábrica que lanza o vacía, entropía inválida: todos dan `simulation_unavailable` y el almacén no recibe ninguna creación. Cero efectos fuera del proceso: el mundo no usa HTTP, `wp_mail`, cron, `wpdb`, cookies ni lee el entorno (la prueba lo comprueba sobre el código sin comentarios y con una llave «real» sembrada en el entorno que no aparece en ninguna salida). Un intento a través del hueco `network` se cuenta y detiene la ejecución (`isolation_failure`, mundo borrado).
4. **Repetir y tras interrupción.** `Run::resume()` reconstruye un mundo nuevo con la hora virtual y versión guardadas. Reenviar un evento ya aplicado devuelve el resultado original sin ejecutar el efecto. Un evento reclamado pero sin cerrar (caída entre reclamar y aplicar) vuelve `replayed` + `pending` y no se repite; un efecto fallido se cierra con `{error: effect_failed}` sin el detalle interno. `describe()` no incluye secreto, textos del ensayo ni datos personales.

Los nueve huecos (`Run::SLOTS`): `clock`, `identities`, `woo`, `meta` (el `Transport` real con solicitud que solo anota), `ai` (`SimulatedAssistant`), `mail` (`Mail` real entregando a bandeja en memoria), `analytics` (`AnalyticsStore` en memoria), `payments` y `network` (denegada).

## Contrato para SIM08 (semilla)

- Semilla: entero `0..2147483647` (`Run::MAX_SEED`), fijada al arrancar y sin cambio al reiniciar.
- `Run::draw( $seed, $flujo, $indice, $min, $max )` es pura: mismo resultado en cualquier proceso, ejecución o generación. `flujo` es `^[a-z0-9._-]{1,40}$`; usar un flujo por tipo de dato evita acoplar secuencias.
- `World` ya deriva de ahí las identidades (`identities->customer(n)`, `agent(n)`): nombres ficticios, teléfonos `57300555…`, correos `@example.invalid`. Los números de pedido de Woo parten en 1001 en cada mundo.
- Reloj inicial: lo fija quien llama (`Run::start(..., $virtual_start)`); el caso de las historias es 09:00 de Bogotá = `2026-12-21T14:00:00Z`.

## Contrato para SIM02 (rutas, sin implementarlas)

Cada ruta se apoya en un método de `Run`; el ámbito (capacidad, nonce, sitio y actor de la sesión WP) lo resuelve la ruta y se pasa a `Run::resume( $store, World::factory(), $reloj, $run_id, $site, $actor )`.

| Ruta propuesta | Método |
|---|---|
| `POST /simulation/runs` | `Run::start()` |
| `GET /simulation/runs/{id}?after=` | `describe()` + `events( $after )` |
| `POST /simulation/runs/{id}/events` | `submit( event_id, expected_version, role, kind, data, effect )` |
| `POST /simulation/runs/{id}/advance` | `advance( event_id, expected_version, seconds )` |
| `DELETE /simulation/runs/{id}` | `end()` |
| (reinicio) | `restart()` |

Errores (`OperationRejected::$reason`): `invalid_request`, `not_found` (id ajeno, de otro sitio o actor, borrado o malformado; sin oráculo), `expired`, `conflict` (clave reutilizada con otro cuerpo, versión atrasada, generación distinta), `effect_failed`, `isolation_failure`, `simulation_unavailable`. La validación de `kind` y `data` contra el escenario le toca a SIM02/SIM05+; `Run` solo impone roles (`customer|agent|supervisor|system`, que nunca amplían permisos WP), forma de `kind`, tope de 4 KiB, profundidad 4 y rechazo de URLs, rutas, `..` y esquemas de archivo. SIM02 debe aportar el `SimulationStore` persistente (el de memoria no sobrevive al proceso) con las mismas garantías de atomicidad de `append`/`restart`, y llamar a `Run::sweep()` para la caducidad.

## Resultados

| Comando | Resultado |
|---|---|
| `bash tools/chat-test.sh SIM01` | Pasaron 1 de 1 (sobre MySQL desechable, que SIM01 no usa) |
| `bash tools/chat-test.sh F02 F03 META02 CON02` | Pasaron 4 de 4. F03 revisa las capas de `Run.php` y del puerto |
| `php -n -l` en los 4 PHP | sin errores de sintaxis |
| `node docs/chat-bsc/plan/tablero.cjs check` | Validación correcta · 303 fichas |
| `git diff --check` | sin errores en lo propio (solo avisos de fin de línea de archivos ajenos) |
| Playwright `bsc-chat-app01.spec.js` | ver nota al final |

## Límites sin verificar

- El almacén de producción para SIM02 no existe: la durabilidad real ante una interrupción del proceso solo se probó reconstruyendo `Run` sobre el mismo almacén en memoria.
- Los adaptadores `woo`, `payments`, `analytics` y `network` son dobles mínimos en memoria; SIM05–SIM07 los ampliarán. El hueco `network` es un centinela: bloquea lo que pase por él, no intercepta sockets del proceso. La garantía de «cero HTTP» descansa en que `World` no contiene ningún cliente y en la prueba sobre el código; QA11 hace la comprobación con contadores a nivel de proceso.
- La declaración `simulated: true` la hace la fábrica: protege contra errores de ensamblaje, no contra código malicioso dentro de la fábrica.
- Efectos con semántica «a lo sumo una vez»: se reclama la clave antes de aplicar, así que una caída intermedia deja el evento `pending` (visible) y no lo repite; reintentarlo es decisión del escenario.
- No se hicieron mutaciones sobre la prueba (por ejemplo, retirar la comparación de generación) para ver que falla.

## Reversión

Borrar los cuatro archivos nuevos. Nada más depende de ellos (no hay cableado a `Module.php` ni a rutas), así que no hay datos, claves de deduplicación ni tablas que conservar.

## Nota sobre Playwright

`bsc-chat-app01.spec.js` (desktop, 1 worker, sin reintentos) falló en sus 14 casos (~10 s cada uno, tiempo de espera), también los que solo cargan la página. SIM01 no toca la aplicación React, SCSS ni PHP del flujo de wp-admin, así que no hay relación causal conocida, pero no se diagnosticó (probable sitio local `bsc.local` apagado o sin sesión). Queda **sin verificar**; hay que repetirlo con el sitio en marcha.
