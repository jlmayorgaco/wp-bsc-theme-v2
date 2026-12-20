# SIM08 · Generar una tienda ficticia coherente y reproducible

Base `ca1a34c` (rama MVP2; durante el trabajo otros ejecutores avanzaron `HEAD`), ejecutor `sonnet-sim08`. Datos inventados; sin red, sin credenciales, sin tocar `bsc.local` ni WooCommerce.

## Estado inicial

No existía ningún generador de tienda ficticia. SIM01 aportaba `Run::draw()` (semilla), `World` (nueve adaptadores falsos) y el puerto `SimulationStore`. La demo de la bandeja (`demo.js`) solo lleva ocho perfiles en memoria y no cubre las ocho áreas.

Riesgo señalado en SIM01: `World.php:237` genera el teléfono con tres dígitos sorteados, lo que colisiona con 50 perfiles. **No se editó `World.php`**: `SeedShop` no usa `World::identities()` y asigna teléfonos por posición (`57000555` + 4 dígitos, único por construcción). El riesgo sigue en `World::identities()` para quien la use con muchos perfiles.

## Qué se añadió

| Archivo | Papel |
|---|---|
| `plugins/bsc-chat/src/Infrastructure/Simulation/ScenarioData.php` | Tablas fijas: nombres, marcas inventadas, familias y precios, guiones de conversación, preguntas frecuentes, costos ficticios. |
| `plugins/bsc-chat/src/Infrastructure/Simulation/SeedShop.php` | `generate()` (entidades base), `derive()` (proyección por sección y totales esperados), `load()` (carga en el mundo de una ejecución), `opaque_ids()`, `encode()` y `content_hash()`. |
| `plugins/bsc-chat/tests/fixtures/simulation/seed-42.json` | Fixture: la muestra mínima completa (datos, proyección y esperados) y, de la de exhibición, huella, conteos y totales. |
| `plugins/bsc-chat/tests/integration/SIM08.php` | Prueba de integración. |

Ningún archivo compartido modificado (`Module.php`, `Routes.php`, `World.php`, plantillas). No hay rutas: SIM02 las expone y SIM09 conecta las vistas. Sin compilados que regenerar.

## Los dos tamaños (semilla 42, 09:00 de Bogotá = `2026-12-21T14:00:00Z`, COP)

| | `min` | `full` |
|---|---|---|
| Perfiles | 8 | 50 |
| Actividad | 30 días | 182 días (seis meses) |
| Productos / variantes | 12 / 22 | 24 / ver fixture |
| Pedidos | 17 | 107 |
| Hilos / mensajes | 21 / 115 | 127 / 647 |
| Campañas / talleres | 2 / 2 | 6 / 6 |
| Generación | ~30 ms | ~45 ms |
| Neto COP | 2.418.700 | 13.935.900 |

Contenido: 6 marcas con el sufijo «Lab Ficticio» (por indicación del coordinador, para no parecerse a marcas reales), 14 familias de producto, tamaños, precios COP redondeados a cien, variantes agotadas, bajas y disponibles; equipo de cuatro personas; clientas con consentimiento, cumpleaños, ciudad y tarifa; pedidos con líneas, envío, cobro, entrega y devoluciones parciales o totales; carritos con recordatorio; conversaciones por Web, WhatsApp e Instagram con notas internas, notas de voz y pantallazos sintéticos (solo `asset_key`, sin ruta ni imagen); campañas con grupo de control; talleres con aforo; libro de puntos.

Historias fijas por posición de clienta (ambos tamaños): referencia de compra y devolución parcial (c01, por Web, más una reacción adversa con traspaso sin diagnóstico), entrega «no me llegó» (c02), pago pendiente (c03), carrito (c04), espera larga de 61 h (c05), pausa del asistente (c06), baja (c07), nota de voz y pantallazo con instrucción maliciosa en el OCR (c08, el pedido sigue pendiente). **c03 y c06 son homónimas** («Renata Tamayo»): cuentas, hilos y pedidos distintos, y las dos disputan la última plaza del taller próximo.

## Cómo cumple cada criterio

1. **Misma semilla y reloj, mismo contenido; aislamiento distinto.** Todo sale de `Run::draw()` y de la hora de inicio; sin decimales ni orden de claves dependiente del proceso. La prueba genera dos veces y compara bytes, compara contra la fixture, y comprueba que otra semilla o otro reloj cambian el contenido. `load()` registra un evento `seed_load` y entrega identificadores opacos derivados de `run_id` y generación (no de la semilla): dos ejecuciones con idéntico contenido comercial no comparten ninguno, y reiniciar los renueva.
2. **Reconciliación.** La prueba recalcula desde las entidades (no desde la proyección): total del pedido, envío, cobro, stock (`inicio − vendido + devuelto = actual`), totales COP, neto, suma de períodos semanales, cohortes, campañas (conversión única por destinataria, ventana de 7 días, control sin envíos), puntos (saldo nunca negativo) y cola (en Inicio, Conversaciones, Informes, Equipo y esperados). Una métrica es `{status, value, reason}`: `value` con cero real, `empty` (semana de cierre por inventario, sin ninguna actividad) y `hidden` (cohorte o grupo de control menor que 5). `empty` y `hidden` llevan `value` nulo; la prueba recorre toda la proyección y exige que haya de los tres tipos en ambos tamaños.
3. **Acuse pendiente y cero lecturas reales.** Se añade un evento sin cerrar en la generación 1, se reinicia, y la generación 2 no lo contiene ni acepta su cierre tardío ni su callback; la carga se rehace con el mismo contenido y los pedidos no se duplican (17 en el libro, no 34). `SeedShop` y `ScenarioData` no contienen WordPress, WooCommerce, base, entorno, red ni archivos (la prueba escanea el código sin comentarios). Solo `load()` escribe, y únicamente en el libro de pedidos y la pasarela falsos del mundo; los efectos en Meta, correo, IA, analítica y red quedan en cero.

Entrega para SIM09: `derive()` da una proyección por cada una de las ocho áreas (`home`, `conversations`, `assistant`, `automations`, `campaigns`, `reports`, `team`, `settings`) y `expected.purchase_return` (pedido 1001, c01: total 160.600, devolución 80.300, neto 80.300, puntos +160 −80 = 80, una unidad repuesta) más `expected.world` (pedidos, cobros, devoluciones y neto en el libro y la pasarela falsos). `load()` devuelve datos, proyección, esperados e identificadores opacos.

## Comandos y resultados

| Comando | Resultado |
|---|---|
| `bash tools/chat-test.sh SIM08` | Pasaron 1 de 1 (tres ejecuciones seguidas) |
| `bash tools/chat-test.sh F02 F03 MVP01 SIM01 SIM08` | Pasaron 5 de 5 |
| `php -n -l` en los 3 PHP | sin errores |
| `node docs/chat-bsc/plan/tablero.cjs check` | Validación correcta · 303 fichas |
| `git diff --check` sobre los archivos de la ficha | sin errores |

La prueba también audita `min` con semillas 0, 7, 99999 y 2147483647 y `full` con 7, con las mismas invariantes.

**Mutaciones** (copia de la prueba sin la comparación con la fixture, para que las auditorías respondan por sí solas; todas revertidas y verificadas con `cmp`): ignorar la baja al armar campañas, no marcar la semana de cierre como vacía, teléfonos de tres dígitos, enviar a la clienta del grupo de control, y no renovar los identificadores al reiniciar. Las cinco hacen fallar la prueba con el mensaje esperado.

Para regenerar la fixture tras un cambio intencional del generador hay que reescribirla con `SeedShop::encode()` de la misma estructura que arma la prueba; no hay modo automático de escritura.

## Nota para SIM09

Los teléfonos `57000555xxxx` no son marcables a propósito: nunca deben llegar a una persona real. Las validaciones que exigen un móvil colombiano real (`SpecialOrder.php:119`) tendrán que aceptar este rango de ficción solo dentro de una ejecución de simulación.

## Límites sin verificar

- Los nombres de marca y de persona son inventados (marcas con sufijo «Lab Ficticio») pero no se cotejaron con registros de marcas ni de personas; la prueba solo descarta una lista corta de apellidos y nombres conocidos.
- Los teléfonos `57000555xxxx` no son asignables (el número nacional colombiano no empieza por 0) según el plan de numeración que conozco; no se verificó contra la fuente oficial.
- La proyección no tiene consumidores todavía: SIM09 decidirá si le sirve esa forma. `home.last_7_days` y los períodos semanales usan la fecha de creación del pedido, no la de aprobación (difieren minutos).
- Los escenarios S01–S15 de `SIMULACION.md` no se recorren aquí; los datos dejan las condiciones iniciales (homónimas, última plaza, baja, pantallazo, pago pendiente, entrega dudosa, carrito, control de campaña).
- `load()` conserva la semántica «a lo sumo una vez» de SIM01: si el proceso cae entre reclamar y aplicar, el evento queda pendiente y no se repite solo.
- La fixture pesa ~160 KB. No se probó en CI ni con otros fines de línea del checkout (la prueba normaliza CRLF).
- No se ejecutó Playwright: no se tocó la app React ni SCSS.

## Reversión

Borrar `ScenarioData.php`, `SeedShop.php`, `tests/fixtures/simulation/seed-42.json`, `tests/integration/SIM08.php` y este archivo. Nada más depende de ellos: no hay cableado a rutas, tablas, opciones ni cron.
