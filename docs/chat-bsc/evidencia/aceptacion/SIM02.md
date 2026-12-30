# SIM02 · Evidencia de aceptación

Ficha: exponer escenarios y comandos de simulación. Ejecutor `sonnet-sim02`. Base `5481703` (rama MVP2), con cambios locales ajenos en la app React (UX06 y UX12). Estado: en revisión, sin cerrar.

## Qué se entrega

Seis operaciones REST bajo `bsc-chat/v1`, todas con la capacidad nueva `bsc_chat_simulate` y su descriptor `routes/simulation.php`:

| Operación | Método y ruta | Resultado |
|---|---|---|
| `Simulation_scenarios` | `GET /simulation/scenarios` | Escenarios, eventos permitidos por rol, guiones, límites y ejecuciones vivas de la persona. Limpia las caducadas del sitio. |
| `Simulation_create` | `POST /simulation/runs` | Crea el mundo aislado (semilla 42 por omisión, 09:00 de Bogotá) y carga la tienda ficticia de SIM08. |
| `Simulation_read` | `GET /simulation/runs/{run_id}?after=n` | Estado saneado y eventos con versión mayor que el cursor. |
| `Simulation_event` | `POST /simulation/runs/{run_id}/events` | Un evento de los seis permitidos, con rol, hilo y guion de la tienda ficticia. |
| `Simulation_advance` | `POST /simulation/runs/{run_id}/advance` | Adelanta el reloj virtual (1 s a 366 días). Nunca retrocede. |
| `Simulation_delete` | `DELETE /simulation/runs/{run_id}` | Borra solo el mundo de la ejecución. Repetir da `deleted: false`. |

Piezas: `SimulationController` (adaptador HTTP sobre `Run`, `World` y `SeedShop` de SIM01 y SIM08), `PersistentStore` (almacén persistente del puerto `SimulationStore`, filas `bsc_chat_sim_*` de la tabla de opciones, nunca tablas comerciales), contrato `docs/chat-bsc/contratos/Simulacion.yaml`.

Conexión real: `Module::resolve()` entrega el controlador solo si el módulo no está apagado y `BSC_CHAT_SIMULATION_RUNS` está encendida. Apagada, `Routes` rechaza `simulation.php` y no se registra ninguna ruta (404). `Routes` aplica sesión, nonce y capacidad antes de leer el cuerpo o buscar la ejecución (SEC05), y el recibo HTTP por `Idempotency-Key`.

## Resultado inicial (antes de cambiar)

`bash tools/chat-test.sh HTTP01 SIM01 SIM08 QA07 SEC05` pasó 5 de 5. No existían rutas de simulación: `SimulationStore` solo tenía el almacén en memoria de `World::memory_store()`.

## Pasos, esperado y observado por criterio

Prueba: `plugins/bsc-chat/tests/integration/SIM02.php`. Arranca el camino real (descriptor, `Routes`, `RequestGuard` con recibos cifrados, `SimulationController`, `Run`, `World`, `PersistentStore`) sobre la MySQL desechable de `tools/chat-test.sh`, con reloj real fijo `2026-12-20T12:00:00Z` y semilla 42. Sin WordPress, sin red y con llaves reales de ejemplo en el entorno.

**Criterio 1. Repetir un evento con igual clave y versión da la misma secuencia. Otro actor, firma vieja o reloj regresivo se rechazan.**
- Mismo `event_id` y mismo cuerpo con otra `Idempotency-Key`: `replayed: true`, misma versión y resultado, sin evento nuevo. Con la misma clave HTTP: respuesta idéntica. Observado: pasa.
- Dos ejecuciones con la misma semilla y los mismos comandos producen la misma secuencia (versión, hora virtual, rol, tipo y resultado) y la misma huella comercial. Con otra semilla la huella cambia. Observado: pasa.
- Otro actor: 404 igual al de una ejecución inexistente (mismo código y mensaje). Versión atrasada o adelantada: 409. Mismo `event_id` con otro cuerpo: 409. «Firma vieja» se prueba como versión atrasada y como `event_id` reutilizado. Los rechazos no avanzan la versión.
- Reloj regresivo: `seconds` 0, −60, 31622401 o texto dan 400. El reloj virtual solo sube (`2026-12-20T14:00Z` → `15:00Z` → `2027-01-19T15:00Z`). Observado: pasa.

**Criterio 2. Solo datos de fixtures. 30 min inactivos expiran y se limpian. Nunca destinos, comandos PHP ni URL libres.**
- 17 cuerpos de evento inválidos dan 400: rol que no corresponde, rol `system`, hilo o guion fuera de la tienda ficticia, hilo o guion con URL, `kind` desconocido (`run_php`), campo `to` con teléfono, campo `text` libre, `event_id` con espacios o vacío, versión negativa o como texto, sin hilo. Siete cuerpos de creación inválidos (escenario con URL, semilla fuera de rango o como texto, campo extra, vacío) y dos crudos (no objeto, JSON truncado) dan 400.
- Caducidad: la ejecución creada a las 12:00 vence a las 12:30; leerla a las 12:29 y a las 12:58 la renueva hasta 13:28; a las 13:29 responde 404 y deja cero filas. Otra persona al pedir el catálogo borra las ejecuciones caducadas del sitio. Con uso continuo cada 20 minutos, a las 4 horas responde 404 (tope duro). Eventos y adelantos sobre una caducada: 404.
- Solo hay filas `bsc_chat_sim_*` en la tabla de opciones; la tabla de eventos solo guarda recibos HTTP. Las respuestas no contienen la llave de ejemplo, `secret`, teléfonos `57000555`, marcas «Lab Ficticio», nombres de la tienda ficticia ni `http`. Los efectos de Meta, IA, correo, analítica y red quedan en cero.

**Criterio 3. Repetir desde estado limpio y tras una interrupción: trazable, sin efectos duplicados ni secretos o datos personales.**
- Interrupción: se deja un evento reclamado sin cerrar y se arranca un proceso nuevo (controlador, almacén y rutas nuevos sobre la misma base). Retoma versión y hora confirmadas con un mundo sin efectos heredados. Reintentar el evento interrumpido devuelve `pending: true` sin repetirlo. Un evento viejo sigue deduplicado. Observado: pasa.
- Arranque abortado (fábrica de adaptadores que falla): 503 y cero filas nuevas.
- Creación repetida con la misma clave HTTP: una sola ejecución. Cuarta ejecución de una persona: 429 y cero filas.
- Borrado: ajena `deleted: false` sin tocar nada; propia `deleted: true` con sus dos filas fuera; repetir con la misma clave devuelve el mismo recibo; con otra clave, `deleted: false`. La otra ejecución sigue intacta.
- Bitácora `bsc_chat_sim_audit` (últimas 200): crear, evento, adelanto y borrar, con actor, ejecución, versión y resultado (`replayed` consta). Sin guiones, hilos ni secretos.

**SEC05.** Con la usuaria que tiene `bsc_chat_read` y `bsc_chat_configure` pero no `bsc_chat_simulate`, las diez variaciones (cuerpo válido o inválido, ejecución propia o inexistente) devuelven un único 403 idéntico. Sin nonce o con nonce falso: 401. Las denegaciones no crean filas.

## Mutaciones comprobadas

Se desactivó a mano la validación del hilo y el tope de ejecuciones por persona: `SIM02` falló en cada caso («hilo fuera del mundo», «cuarta ejecución»). Desactivar la comprobación del tope duro en `find()` no hizo fallar la prueba porque `touch` y `min()` lo aplican dos veces; se dejó la doble defensa.

## Comandos y resultados

- `bash tools/chat-test.sh SIM02`: pasó 1 de 1.
- Suite completa `bash tools/chat-test.sh`: 171 de 176, con HTTP01, SIM01, SIM08, SEC01 a SEC05, QA07, F04 y F09 en verde. Fallan APP01 a APP05 («La recompilación en memoria coincide con lo versionado»): los fuentes de la app React tienen cambios sin compilar de UX06 y UX12. SIM02 no toca `app/src` ni `assets/app`. En una primera pasada fallaron F04, F09, QA07, SEC01, SEC03 y SEC05 por la capacidad y las rutas nuevas; se corrigieron con las ediciones listadas abajo.
- `php -l` sin errores en cada PHP tocado. `node docs/chat-bsc/plan/tablero.cjs check`: validación correcta. `git diff --check`: sin errores (solo avisos de fin de línea de archivos React ajenos).

## Archivos

Propios: `plugins/bsc-chat/routes/simulation.php`, `src/Http/SimulationController.php`, `src/Admin/Capabilities.php` (añade `bsc_chat_simulate`), `src/Module.php` (3 imports, rama en `resolve()`, `simulation_runs_flag()`, `simulation_controller()`), `docs/chat-bsc/contratos/Simulacion.yaml`, `tests/integration/SIM02.php`, esta evidencia. `RouteDescriptors.php` no hizo falta tocarlo.

Fuera de la lista, necesarios para que la capacidad y las rutas pasen las suites existentes: `src/Infrastructure/Simulation/PersistentStore.php` (nuevo; el puerto lo pedía y la ficha no lo reservaba), `tests/fixtures/privacy/matrix.json` (rol administradora y seis filas `registered: false`), `docs/chat-bsc/operacion/capacidades.md` (fila de la capacidad, la exige SEC05), `tests/integration/F04.php` (11 capacidades), `F09.php` (carga la clase del descriptor) y `QA07.php` (116 filas).

## Límites sin verificar

- Concurrencia real entre dos procesos PHP: el almacén bloquea la fila de la ejecución con `FOR UPDATE` dentro de la transacción del comando, pero solo se probó secuencialmente.
- No se probó contra WordPress real ni contra el motor de MariaDB: la prueba usa MySQL 8 y un adaptador mínimo de `wpdb`. `get_results`, `esc_like` y el prefijo de la tabla de opciones son los de `wpdb` por contrato.
- Un fallo de aislamiento dentro del comando revierte la transacción, así que el borrado que hace `Run` en ese caso no se confirma. Hoy ningún efecto del controlador puede tocar la red, pero la defensa no está probada de punta a punta.
- Un comando rechazado (409, 400) revierte su transacción: no deja entrada en la bitácora ni recibo. Solo se auditan los comandos aplicados.
- No hay limpieza pasiva: las ejecuciones caducadas se borran cuando alguien usa estas rutas o intenta leerlas. No se enganchó al barrido periódico de Action Scheduler.
- `capability_health()` informará `bsc_chat_simulate` como sin asignar hasta que se conceda a un rol. Ningún rol la recibe por código ni por migración.
- `BSC_CHAT_SIMULATION_RUNS` no está en `Configuration::FLAGS` (no se tocó); se lee con la misma resolución de banderas, pero el diagnóstico no la lista.
- Sin interfaz: SIM03 y SIM09 consumen estas rutas.

## Reversión

1. Apagar `BSC_CHAT_SIMULATION_RUNS` (o quitarla): las rutas dejan de registrarse y nada más cambia.
2. Retirar `bsc_chat_simulate` de los roles que se la hayan concedido.
3. Revertir el diff de `Capabilities.php`, `Module.php`, `matrix.json`, `capacidades.md`, `F04.php`, `F09.php` y `QA07.php` y borrar los archivos nuevos. Las filas `bsc_chat_sim_*` de la tabla de opciones se pueden borrar sin efecto en la tienda; tras 30 minutos de inactividad quedan caducadas, pero solo se borran cuando alguien vuelve a usar estas rutas; para retirarlas antes, bórralas a mano.
4. Las claves de deduplicación y los datos ya confirmados viven en esas filas y en los recibos HTTP (`bsc_chat_events`); apagar la bandera no los toca.
