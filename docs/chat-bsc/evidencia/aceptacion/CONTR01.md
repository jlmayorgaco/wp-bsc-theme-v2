# CONTR01 · Inventario de contratos activos y diferencias

Ejecutor `sonnet-contr01`. Base `e45fdce` (MVP2), árbol compartido con PERF04, UX07 y VENTA03 en curso. Sin red externa, sin base de datos de producción y sin escribir en `assets/`.

## Qué se entrega

| Archivo | Cambio |
|---|---|
| `tools/check-chat-contracts.cjs` | Nuevo. Verificador de solo lectura y determinista. Código de salida 1 si hay una sola divergencia. |
| `docs/chat-bsc/contratos/registro.json` | Nuevo. Inventario de los 21 archivos de contrato, sus operaciones, los 19 archivos `routes/*.php`, condiciones de montaje, rutas internas (ninguna), retiradas (ninguna) y reglas de error (404 uniforme de SEC01, `window_closed` de SEC03). |
| `docs/chat-bsc/API.md` | Corregido el recuento de esquemas (42 → 44), documentados el 404 uniforme de la bolsa y el 422 `window_closed`, y añadido el apartado «Contratos activos» con el inventario que el verificador exige. |

No se tocó PHP. Con la reserva ampliada se corrigieron `openapi.yaml`, los dos mapas de la raíz y `contratos/*.yaml` (incluido el nuevo `NEG09.yaml`).

## Cómo funciona el verificador

`node tools/check-chat-contracts.cjs` (`--json` para máquina; `--print-registry` imprime el registro que corresponde al estado real, sin escribirlo). No ejecuta PHP: lee `Routes::OPERATIONS`, `CART_OPERATIONS`, `Capabilities::ALL`, el `match` de `valid_query`, `WebhookController` y los `routes/*.php` con un lector de literales PHP (arreglos, cadenas, enteros, variables asignadas y la unión `+`). Una expresión no estática se informa como divergencia `ESTATICO` en lugar de ignorarse. Contrasta con `openapi.yaml`, `extensiones.openapi.yaml`, `reportes.openapi.yaml`, `contratos/*.yaml`, `registro.json` y `API.md`.

Comprueba por operación: método, ruta, capacidad (`x-wp-capability`), estado de éxito único, `x-descriptor`, marcadores de ruta, parámetros de consulta, cuerpo (campos, obligatorios, tipo, límites, enums, `additionalProperties: false`, `allOf` aplanado), `Idempotency-Key` y códigos de error derivados del código: 401 y 403 (o 404 sin 403 en la bolsa), 400, 409 en comandos, 404 con `{thread_id}`, 403 y 429 en rutas públicas y 422 `window_closed` en `Inbox_send`. Además: ruta huérfana, contrato huérfano, `operationId` o método y ruta duplicados, rutas solapadas, YAML ilegible, registro y API.md desalineados, y el aislamiento de la simulación.

## Resultado inicial y final (criterios)

Estado de partida: `registro.json` y el verificador no existían; el contrato de SIM02 y PERF03 no estaba inventariado.

1. **Cobertura base frente a rutas montadas.** Base: 39 operaciones = 35 de `Routes::OPERATIONS` + 4 de `WebhookController` (todas con contrato en `openapi.yaml`, que tiene 39 operaciones, 33 rutas y 44 esquemas). Montadas por descriptores: 77 en 19 archivos. Total montado: 116 (112 sin contar los 4 webhooks); con operación en algún contrato: 112 de 112 tras añadir `Campaigns_results`, `Demand_lost` y `Demand_objections`; `Simulacion.yaml` ya se lee y sus 6 operaciones se comparan. El verificador falla por ruta huérfana, duplicada o con capacidad distinta (probado con mutaciones, abajo).
2. **Simulación aislada.** Las 6 rutas `/simulation/*` usan `bsc_chat_simulate` y `SimulationController`; ninguna otra ruta usa ese manejador; `SimulationController` y `Application/Simulation/*` solo importan Application\Simulation, Infrastructure\Simulation, Ports, Domain y `OperationRejected`, y no usan `wpdb`, `Module`, objetos o funciones de WooCommerce, ni red. Resultado: sin divergencias de tipo `SIMULACION`. Es una comprobación estática: la prueba de comportamiento de que no delega es la de SIM02.
3. **Repetición y datos.** La salida es idéntica entre ejecuciones (`cmp` de dos corridas sin diferencias), no escribe archivos (`git status` igual antes y después; sin `writeFile`) y el inventario solo contiene identificadores públicos de operaciones. No hay secretos ni datos personales.

## Correcciones aplicadas (ampliación de la reserva a contratos)

Estado de partida: 91 divergencias. Estado final: **0 divergencias y 0 excepciones** (`node tools/check-chat-contracts.cjs --strict` sale con 0; enganchado a `npm run lint` como `lint:chat-contracts`).

- YAML ilegibles: `IA23.yaml` y `Simulacion.yaml` con comillas en los valores con `: ` y con comas.
- SEC01: `openapi.yaml` ya no documenta 403 en las 5 operaciones de la bolsa (404 uniforme); `Err404` lo explica. SEC03: `Inbox_send` lleva 422 `window_closed` (código `bsc_chat_window_closed`).
- Contratos nuevos derivados del código: `contratos/NEG09.yaml` (`Demand_lost`, `Demand_objections`) y `Campaigns_results` dentro de `MKT01.yaml`.
- 401, 403, 400 y 409 que el código emite y faltaban (ADM20, ADM06, ADM11, ADM13, ADM18, IA13, MKT01, OPS07, extensiones); `Idempotency-Key` como parámetro de cabecera en los 12 comandos que no lo tenían.
- Cuerpos: cotas (`minLength`, `maxLength`, `minimum`, `maximum`) en unos 40 campos; `Knowledge_update` y `Playbook_draft` se leían vacíos porque `allOf` no se aplanaba (era el verificador, no el contrato); `Playbook_publish` y `unpublish` admiten 0 como el código.
- El verificador ahora también falla por `$ref` sin destino (lo destapó una corrección propia) y por excepciones vencidas o sin motivo.

### Discrepancias de código que se reportan, no se corrigen aquí

1. **`Simulation_event` (resuelto en integración).** El contrato exige `thread`; el descriptor lo declara opcional. `SimulationController::event` lo rechaza con 400 si falta, así que el efecto es el del contrato y no hay riesgo de seguridad. Gana el contrato: hilo obligatorio en los seis tipos; integración puso `required => true` en `routes/simulation.php` y vació `exceptions` en el registro.
2. **`Playbook`: +1 en `avoid`, `priorities` y `situations` (11, 6 y 8 frente a 10, 5 y 7).** Es deliberado y está dicho en el descriptor: el servidor responde `too_long` con el campo en lugar de un 400 genérico; el borrador puede guardar un exceso, pero el dominio (`Playbook::too_long`) bloquea publicar y recorta antes de llegar al modelo. El código es más laxo que el contrato de negocio solo en el borrador, sin riesgo. Gana el código: el contrato ahora declara `maxItems` 11, 6 y 8 y el límite de publicación en `x-publish-max-items` (10, 5, 7). Sin excepción en el registro.
3. Observación sin cambio: `ask` tiene tope 6 en el descriptor y 3 en el dominio, igual que arriba.

## Comandos y resultados

- `node tools/check-chat-contracts.cjs` → 0 divergencias y 0 excepciones; con `--strict`, salida 0.
- Mutaciones sobre una copia en el scratchpad (no en el repositorio): cambiar la capacidad de `Ops_status`, renombrar un `operationId` de ADM01, repetir un método y ruta en un descriptor y añadir un `use` prohibido a `SimulationController` produjeron respectivamente `PERMISO` y `API_MD`, `HUERFANA_RUTA` más `HUERFANO_CONTRATO` más `REGISTRO`, `DUPLICADA` y `SIMULACION`.
- Dos ejecuciones consecutivas: salidas idénticas.
- `bash tools/chat-test.sh HTTP02` → Pasaron 1 de 1 (antes y después; no toqué PHP).
- `node tools/check-js-syntax.js`, `node tools/check-mojibake.js` → correctos.
- `node docs/chat-bsc/plan/tablero.cjs check` → validación correcta. `git diff --check` → sin errores (solo avisos de fin de línea ajenos).
- `npm run check` **no se ejecutó**: recompila CSS y la app React y reescribiría `assets/`, que esta tanda reserva al coordinador.

## Límites sin verificar

- No se compara la forma de las respuestas por campo (los manejadores devuelven arreglos sin esquema estático); solo el estado de éxito y, en la base, el nombre del esquema de respuesta frente a API.md. Tampoco se documenta `ETag`, `If-None-Match` ni el 304 de las lecturas (PERF04 está ampliando eso en `Routes.php` en este mismo momento).
- Las condiciones de montaje (`BSC_CHAT_SIMULATION_RUNS`, canal Web) se comprueban por texto en `Module.php`, no arrancando WordPress.
- `Routes.php` y `Module.php` tenían cambios sin confirmar de otras fichas al medir; si cambian rutas, repetir.
- Las reglas de error se derivan del código; el 409 y el 400 exigidos se derivan de `RequestGuard` y de la validación de `Routes`, no de una prueba por operación.

## Reversión

Borrar `tools/check-chat-contracts.cjs` y `docs/chat-bsc/contratos/registro.json` y restaurar `docs/chat-bsc/API.md` con `git checkout -- docs/chat-bsc/API.md`. No hay datos ni claves de deduplicación asociados.
