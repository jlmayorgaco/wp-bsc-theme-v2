# POS04 · Contrato de transportadora y piloto sin despachos

Ejecutor: `sonnet-POS04`. Rama `MVP2`, sin Git que cambie estado ni red. No se marca como aprobada.

## Resumen

- Puerto `CarrierGateway` con cuatro operaciones: `query`, `issue`, `cancel`, `reconcile`, más `key()` y `live()`. Las que escriben llevan clave idempotente.
- Adaptador `CarrierSandbox`: en memoria, determinista, sin red, archivos, base de datos, reloj ni azar. No integra ninguna transportadora real.
- **No está conectado** en `Module.php` ni en Pedidos BSC. El ingreso manual de la guía (`bsc_ajax_save_tracking`) sigue siendo la única vía. La prueba lo comprueba sobre el código fuente.
- Una integración de ensayo nunca se presenta como activa: `live()` es falso, las guías llevan prefijo `SBX` y el enlace es `https://sandbox.invalid/guias/…`. `OnTracking::carrier()` no lo autoriza, así que una guía de ensayo no puede producir un aviso a la clienta.

## Archivos

| Archivo | Cambio |
|---|---|
| `plugins/bsc-chat/src/Ports/CarrierGateway.php` | Nuevo, 118 líneas. Interfaz y reglas del contrato (7). Sin dependencias. |
| `plugins/bsc-chat/src/Infrastructure/Store/CarrierSandbox.php` | Nuevo, 398 líneas. Implementa el puerto; `inject()` y `advance()` son solo del ensayo. |
| `plugins/bsc-chat/tests/integration/POS04.php` | Nuevo, 304 líneas. Sin MySQL. |
| `docs/chat-bsc/evidencia/POS04.md` | Este archivo. |

No se tocó nada más (ni `Module.php`, ni `admin/`, ni `app/`, `Outreach`, `messages`, `estado.json`).

## Contrato

Todas las operaciones devuelven la misma forma y nunca lanzan por un fallo del proveedor:
`{status, reason, carrier, guide, link, state}`.

| Operación | Entrada | `status` posibles |
|---|---|---|
| `query( guide )` | código | `found`, `not_found` (`unknown_guide`), `unavailable` |
| `issue( key, shipment )` | clave, envío | `issued`, `replayed`, `conflict`, `blocked`, `rejected` (`invalid_key`, `invalid_shipment:<campos>`, `out_of_coverage`, `duplicate_order`), `uncertain`, `unavailable` |
| `cancel( key, guide )` | clave, guía | `cancelled`, `replayed`, `conflict`, `blocked`, `already_cancelled`, `not_cancellable` (`already_dispatched`), `not_found`, `rejected`, `uncertain`, `unavailable` |
| `reconcile( key )` | clave del intento incierto | `issued`/`cancelled` (`reconciled`), `not_found` (`not_processed`, `unknown_key`), `replayed`, `unavailable` |

Envío: `order_id`, `city_code` (DANE, 5 dígitos), `recipient_name`, `phone` (10 dígitos), `address`, `declared_value`, `weight_grams`, `pieces`, `cod_amount` (0 si no es contraentrega). Campos ajenos se rechazan. El motivo de un envío inválido nombra los campos, nunca sus valores.

Reglas que todo adaptador debe cumplir (detalladas en el docblock del puerto):

1. **Idempotencia.** Misma clave y mismo contenido: `replayed`, misma guía. Misma clave con otro contenido, o con otra operación: `conflict`, sin escribir.
2. **Timeout incierto bloquea.** `uncertain` bloquea el pedido (emisión) o la guía y el pedido (cancelación): cualquier otra emisión o cancelación, también con la misma clave, es `blocked`. Solo `reconcile` lo libera. Si la transportadora sí había procesado, devuelve la guía real; si no, `not_processed` y la clave queda libre.
3. **Falla cierta (`unavailable`).** No procesó nada: reintentar con la misma clave es seguro.
4. **Una guía vigente por pedido.** La segunda emisión es `duplicate_order` y devuelve la guía vigente. Tras cancelar se puede volver a emitir.
5. **Cancelar solo antes de la recogida.**
6. **Sin datos personales en la respuesta** (nombre, teléfono, dirección, municipio, valores).
7. **`live()` solo es verdadero con servicio real y contrato confirmado.**

Cuatro estados del pedido siguen separados (POS01): la guía emitida es despacho; **no** confirma entrega. `delivered` de la transportadora no sustituye la confirmación de la clienta (POS02, `carrier_mismatch`).

## Cobertura y campos para Envía e Interrapidísimo

Hecho a partir del repo y los documentos; **no se consultó ninguna API**.

Lo que ya existe en el repo: ambas están en `OnTracking::CARRIERS` (`envia` → `envia.co`, `interrapidisimo` → `interrapidisimo.com`), con la nota de POS01 de que **los dominios son una suposición**. `docs/chat-bsc/API.md` fija el puerto futuro «sin URL inventada» y `ARQUITECTURA.md` exige validar contrato real, entorno de pruebas, cancelaciones y duplicados antes de habilitar a cada proveedor.

| Dato | Envía | Interrapidísimo |
|---|---|---|
| Existe API de emisión para clientes | Por confirmar con la transportadora | Por confirmar con la transportadora |
| Entorno de pruebas (sandbox) | Por confirmar | Por confirmar |
| Autenticación y credenciales | Por confirmar | Por confirmar |
| Idempotencia nativa (clave del cliente) | Por confirmar. Si no existe, el adaptador depende de la conciliación por pedido | Por confirmar. Igual |
| Cancelación por API y hasta qué estado | Por confirmar | Por confirmar |
| Consulta de estado por guía | Por confirmar | Por confirmar |
| Listado por rango de fechas (conciliación por lote) | Por confirmar | Por confirmar |
| Formato de la guía (largo, caracteres) | Por confirmar. `OnTracking::code` acepta A-Z0-9, 6 a 30 | Por confirmar. Igual |
| Dominio real de rastreo | Suposición `envia.co`: por confirmar | Suposición `interrapidisimo.com`: por confirmar |
| Cobertura (municipios, oficinas, zonas especiales) | Por confirmar. El ensayo usa 4 municipios DANE | Por confirmar |
| Contraentrega y su tope | Por confirmar | Por confirmar |
| Tarifa, tiempos de tránsito | Por confirmar. Hoy no hay mapa por transportadora (POS02/CON04) | Por confirmar |
| Webhooks de estado | Por confirmar | Por confirmar |
| Límites de peso, piezas y valor declarado | Por confirmar. El ensayo usa 70 kg, 10 piezas, 50 000 000 COP: valores de ensayo, no de ellas | Por confirmar |
| Tiempo de espera y política de reintentos | Por confirmar | Por confirmar |

**Campos que faltan hoy en el tema** para emitir (el pedido de WooCommerce los tiene sueltos, no en la forma del puerto):

- `city_code` DANE: el pedido guarda ciudad y departamento en texto; falta la tabla de equivalencia (decisión pendiente 2).
- `phone` normalizado a 10 dígitos, `weight_grams` y `pieces`: el catálogo no garantiza el peso por producto.
- `cod_amount`: viene de NEG04 (contraentrega), sin conversión definida a la guía.
- Un **registro duradero de intentos** (clave, huella, estado, guía, pedido). Hoy solo existe en memoria en el ensayo. No hay tabla ni migración; no se creó (fuera de los archivos propios).

## Pruebas

`POS04.php` corre sin MySQL ni WordPress; usa el autocargador real, `OnTracking::carrier()` y `OnTracking::code()` reales. Se ejecuta directa, invertida y repetida con un objeto nuevo por escenario (sin residuos ni orden).

| Escenario | Qué demuestra |
|---|---|
| `normal` | Emitir, consultar, cancelar, volver a emitir. `live()` falso, código `SBX…`, enlace no autorizado por `OnTracking`, guía desconocida. |
| `idempotency` | 3 repeticiones = `replayed` con la misma guía; clave con otro envío o para otra operación = `conflict`; segundo pedido con guía vigente = `duplicate_order`; cancelación repetida; 6 claves inválidas. |
| `uncertain` | `timeout_applied`: bloqueo con otra clave y con la misma, otro pedido no se bloquea, conciliar sin servicio mantiene el bloqueo, conciliar devuelve la guía real, luego repetir es `replayed`. `timeout_lost`: conciliar da `not_processed` y la clave se reutiliza. Cancelación incierta aplicada y no aplicada. |
| `down` | Caída cierta: reintentar con la misma clave emite una sola guía; consulta y cancelación caídas; fallos no programables rechazados. |
| `dispatched` | Recogida y entregada: `not_cancellable`; avances hacia atrás o desconocidos rechazados. |
| `validation` | 28 valores inválidos por campo (el motivo nombra solo el campo), campo faltante, campo ajeno, cobertura (por defecto y configurada), contraentrega válida; ninguna respuesta repite nombre, teléfono, dirección, municipio ni valor. |
| `isolation` | El código fuente del ensayo no usa red, archivos, reloj, azar ni estado global; `Module.php` y Pedidos BSC no lo mencionan; `bsc_ajax_save_tracking` sigue; dos instancias no comparten estado y el mismo guion da lo mismo; superficie exacta del puerto. |

### Fallos inyectados (8, el código se restauró y se comprobó byte a byte)

| # | Mutación en `CarrierSandbox` | Resultado |
|---|---|---|
| M1 | Quitar el bloqueo por intento incierto | Detectada (`uncertain: otra clave, mismo pedido`) |
| M2 | No detectar la clave reutilizada con otro contenido | Detectada (`idempotency: clave con otro envío`) |
| M3 | Quitar `duplicate_order` | Detectada (segunda guía para el mismo pedido) |
| M4 | `live()` devuelve verdadero | Detectada (`El ensayo no es una integración activa`) |
| M5 | Permitir cancelar tras la recogida | Detectada (`dispatched: ya recogida`) |
| M6 | Enlace con dominio real (`envia.co`) | Detectada (`OnTracking` lo autorizaba) |
| M7 | El timeout sin proceso no marca incierto | Detectada (`timeout sin proceso`) |
| M8 | `reconcile` no libera el bloqueo | Detectada (`ya hay guía vigente`) |

## Comandos y resultados

```
bash tools/chat-test.sh POS04                       → Pasaron 1 de 1.
bash tools/chat-test.sh POS04 POS01 POS02 F03       → Pasaron 4 de 4.   (POS01 y POS02 son las suites de las que depende)
bash tools/chat-test.sh --php plugins/bsc-chat/tests/integration/POS04.php   → POS04 OK (directa)
bash tools/chat-test.sh --php -l <los tres PHP>     → sin errores de sintaxis
bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist <los tres PHP>   → sin hallazgos
```

Primera pasada de PHPCS: 11 errores de docblock y 5 avisos de alineación; se corrigieron (`phpcbf` para la alineación) y la última pasada quedó limpia. Finales de línea LF (0 CR). `tests/architecture/edges.php` devuelve un cierre y no se ejecuta suelto; el puerto no importa nada y el adaptador solo importa `Ports\CarrierGateway`.

## Plan de conexión (para el coordinador; no se editó `Module.php`)

No conectar hasta cerrar las decisiones 1 a 4. Mientras tanto no hay efecto alguno.

1. **Registro duradero de intentos.** Un puerto y una tabla (`bsc_chat_carrier_attempts`: clave única, pedido, huella, estado `done`/`uncertain`, guía, `applied` desconocido en producción) con migración propia. El adaptador real escribe `uncertain` **antes** de llamar y lo resuelve al responder; así un reinicio durante un timeout sigue bloqueando. El ensayo lo imita en memoria.
2. **Bandera.** Opción `bsc_chat_carrier_issue`, apagada por defecto. Con la bandera apagada o con `live() === false`, el botón «Emitir guía» no aparece y Pedidos BSC conserva solo el ingreso manual.
3. **Construcción.** En `Module`, elegir adaptador por opción: `sandbox` solo con una constante de entorno de pruebas; en producción, sin adaptador real, no se registra nada.
4. **Pedidos BSC.** Un botón y un `wp_ajax_*` nuevos (archivo de `admin/`, fuera de esta ficha) que arme el envío desde el pedido, genere la clave `order:<id>:<n.º de intento>` (nunca aleatoria en cada clic), llame `issue` y, solo con `issued`/`replayed`/conciliación positiva, guarde código y enlace por la **misma ruta** de `bsc_ajax_save_tracking`, de modo que `bsc_order_tracking_saved` y POS01 sigan siendo la única puerta del aviso.
5. **Incierto.** Con `uncertain` o `blocked`: mostrar «emisión por conciliar», no ofrecer volver a emitir y agendar `reconcile` (barrido en `Module::periodic()` junto a los de POS01/POS02). La asesora puede seguir ingresando la guía a mano; una guía manual sobre un pedido con intento incierto debe avisar antes de guardarla.
6. **Caso abierto.** Antes de emitir, `OnTracking::promotions_suspended( $order_id )` no bloquea la emisión, pero un caso abierto debe verse en el botón. Quien abre y cierra casos sigue siendo POS02.
7. **Conciliación por lote.** Si la transportadora lo permite, un barrido diario compara guías del día con las del tema (decisión 5). Hoy `reconcile` es solo por clave.

## Decisiones pendientes

1. Con cuál transportadora se empieza, y si tiene API de emisión con entorno de pruebas (**por confirmar con la transportadora**; la tabla de cobertura entera lo depende).
2. Tabla de equivalencia ciudad → DANE y fuente del peso y las piezas por pedido.
3. Quién autoriza una emisión (¿cualquier asesora, o solo administración?) y si pasa por una confirmación como la de dirección (NEG03).
4. Dónde vive el registro duradero de intentos (tabla propia o fila en `bsc_chat_events`) y quién escribe la migración.
5. Si hace falta conciliación por lote además de la de clave.
6. Plazo tras el cual un intento incierto sin conciliar pasa a una asesora.
7. Confirmar los dominios de rastreo reales (heredado de POS01) antes de que cualquier guía emitida pase por `OnTracking`.
8. Qué hace el sistema si la transportadora emite pero el guardado de la guía en el pedido falla (la guía existe y el pedido no la tiene): se propone `reconcile` + reintento del guardado, sin segunda emisión.

## Lo que no funcionó o queda abierto

- La primera versión del adaptador llamaba a una función inexistente (`wp_json_encode_safe`) por un descuido; lo noté al revisar el archivo y lo corregí antes de ejecutar nada (`php -l` no detecta funciones inexistentes). La suite pasó a la primera.
- Que la suite pase a la primera no prueba nada por sí solo; por eso las 8 mutaciones.
- **El ensayo no demuestra el comportamiento real de ninguna transportadora.** El bloqueo por incierto aquí se garantiza dentro del objeto; en producción depende del registro duradero (plan, paso 1). Sin él, un reinicio durante un timeout permitiría una segunda emisión.
- La idempotencia del proveedor real es una suposición; si no la ofrece, la única defensa es el bloqueo y la conciliación por pedido.
- El motivo de `replayed` devuelve el tipo de operación (`issue`/`cancel`) y no el original; es informativo.
- `tests/architecture/edges.php` no se pudo ejecutar suelto; solo se revisó a mano que el puerto no importa nada.
- Sin ejecutar: cualquier llamada a un servicio real, prueba en navegador o con WordPress y WooCommerce, concurrencia entre procesos (el ensayo es de un solo proceso por diseño).

## Reversión

Borrar los tres archivos nuevos y esta evidencia. Sin migración, opción, hook ni cambio en archivos compartidos.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. Pendiente antes de producción: la revisión especializada que pide la ficha, un registro duradero de los intentos de emisión, los datos de Envía e Interrapidísimo y la conexión.
