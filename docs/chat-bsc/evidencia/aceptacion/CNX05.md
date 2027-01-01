# CNX05 · Reportes de ventas, demoras y retención

[Especificación](../../plan/tickets/CNX05.md) · [Analítica](../../ANALITICA.md) · [Puente de ventas](../../../puente-ventas.md)

Implementación local con datos sintéticos y reloj fijo en 2031. Sin red, Meta, WhatsApp, Wompi ni modelos. Ningún interruptor nuevo: el informe no está publicado en REST hasta que se haga la conexión pendiente.

## Piezas

| Pieza | Ruta | Qué hace |
| --- | --- | --- |
| Informe puro | `plugins/bsc-chat/src/Application/Analytics/ChatOutcomesReport.php` | Ventas, demoras y retención sobre filas seudonimizadas que entregan cierres. No consulta ni escribe. |
| Permiso y exportación | `plugins/bsc-chat/src/Http/ChatOutcomesController.php` | Lectura con `bsc_chat_monitor` y exportación con `bsc_chat_configure`, en WhatsApp **y** en Instagram. La constancia de auditoría va antes del archivo. |
| Fuentes de la tienda | `plugins/bsc-chat/src/Infrastructure/Store/ChatSalesSource.php` | Pedidos y devoluciones HPOS con la regla de cobro del libro, canal del hilo `_bsc_chat_thread_id`, clave HMAC de cuenta y libro `BSC_Business_Store::collect`. |
| Prueba unitaria | `plugins/bsc-chat/tests/unit/CNX05.php` | 54 casos deterministas. |
| Prueba de integración | `tests/cnx05-chat-outcomes-integration.php` | Pedidos HPOS sintéticos contra el WordPress local y cuadre con el puente de ventas. |

## Definiciones

- **Ventas del chat.** Un pedido es del chat si su hilo marcado resuelve a WhatsApp o Instagram. Un hilo sin canal resuelto cuenta en el resto, nunca en el chat. Se usa la convención del puente de ventas (BI-01): el cobro cuenta el día de pago de Bogotá y la devolución el día de la devolución, aunque el pedido sea anterior al período. Neto = cobrado − devuelto. Un día puede tener neto negativo.
- **Cuadre.** Libro = chat + resto, en pedidos, devoluciones, cobros y devoluciones en dinero. Un día descuadra si el chat supera al libro en cualquiera de esas cifras o si el chat vendió un día que el libro no tiene. El estado es `reconciled`, `mismatch`, `no_data` (sin libro) o `temporary_failure` (libro caído).
- **Demoras.** Primera respuesta útil y resolución, desde el inicio del episodio. Se dan p50, p90 y p95 por rango más cercano, por canal y franja local (`b00` 0–6 h, `b06` 6–12 h, `b12` 12–18 h, `b18` 18–24 h). Los episodios que empiezan fuera del horario de servicio se informan aparte (`out_of_service`) y no entran en los percentiles del horario. Un episodio sin respuesta cuenta como pendiente y nunca como cero. Con menos de `min_group` muestras no hay percentil (`few_samples` o `no_samples`).
- **Retención.** La cohorte está formada por las cuentas cuya primera compra con neto positivo, dentro de los 365 días previos, cae en el período. Está *atendida* si esa compra vino del chat o si la cuenta tuvo un episodio en los 30 días previos. Recompra significa otra compra con neto positivo dentro de 30, 60 o 90 días. Una ventana solo cuenta si ya se cumplió. Con menos de `min_sample` cuentas maduras (30 por omisión) no hay tasa (`insufficient_sample`). La diferencia entre atendidas y no atendidas solo aparece si ambas tienen tasa. Es una asociación y no un efecto causal: quien escribe al chat ya tiene más intención de compra.
- **Estados.** Cada cifra lleva `value`, `zero`, `hidden`, `no_data` o `temporary_failure`. Una sección cuya fuente falla queda en `temporary_failure` y no en cero. Reintentar no duplica nada, porque el informe no escribe y descarta los pedidos repetidos con datos idénticos. Un pedido repetido con otro importe es un error.
- **Grupos pequeños.** Se oculta un grupo con entre 1 y `min_group − 1` casos (5 por omisión). Si queda uno solo oculto, también se oculta el menor de sus hermanos. Un día se oculta entero (chat, canales y resto `libro − chat`) si el chat, el resto o el libro de ese día son pequeños. El complemento entre días se elige por el tamaño del libro, así que una resta entre el total y los días visibles solo da la suma de dos o más días ocultos. Un día oculto no muestra ni siquiera un cero. El CSV oculta exactamente lo mismo.
- **Sin datos personales.** Las claves de compradora deben ser opacas: un teléfono o un correo se rechazan. La salida no lleva pedidos, devoluciones, cuentas, hilos, episodios ni textos. La consulta HTTP solo admite `from` y `until` con formato de fecha. Cualquier otro parámetro, como una pregunta libre o SQL, devuelve 400.

## Reproducción

```sh
php plugins/bsc-chat/tests/run.php CNX05
bash tools/chat-test.sh CNX05 F03 F05 BI10 BI11
BSC_LOCAL_INTEGRATION=1 php tests/cnx05-chat-outcomes-integration.php   # WordPress local bsc.local con este tema activo
```

## Resultado observado

- `CNX05` (unitaria): 54 PASS, 0 FAIL. La semana del lunes 3 al domingo 9 de febrero de 2031 incluye un pago a las 23:30 de Bogotá, que cuenta el lunes, y devoluciones el miércoles de pedidos de enero, que cuentan el miércoles con neto negativo. Hay un día con 2 ventas del chat, oculto con su resto, y otro día oculto por complemento aunque su chat sea cero. El chat suma 33.000.000 netos frente a 366.000.000 del libro (90 por mil), con libro = chat + resto. Un libro con menos pedidos, un día ausente, la falta de libro y el libro caído dan `mismatch`, `mismatch`, `no_data` y `temporary_failure`. En horario hay 10 episodios: p50 5 min, p90 9 min, p95 10 min. Fuera de horario hay 7, con p50 de 13 h. La resolución tiene 8 muestras y 2 pendientes. Instagram, con 3 episodios, queda oculto. La recompra a 30, 60 y 90 días es de 429, 500 y 571 por mil en las atendidas y de 357, 429 y 500 en las no atendidas (14 y 14). Con muestra mínima 30 no hay tasa. Las ventanas sin cumplir quedan sin dato. Los permisos parciales dan 403. La exportación sin permiso de configuración da 403 y no se audita. La auditoría caída deja sin archivo. Reexportar produce los mismos bytes.
- `tools/chat-test.sh CNX05 F03 F05 BI10 BI11`: pasaron 5 de 5 (F03 incluye la regla de capas del núcleo).
- Integración (`tests/cnx05-chat-outcomes-integration.php`): 13 passed, 0 failed, repetida dos veces sin residuos. Con pedidos HPOS sintéticos, el chat cuadra con el libro y el neto y los pedidos del libro coinciden con `BSC_Business_Analysis::total` del puente de ventas. La venta de las 00:10 queda en su día. Una sola devolución del chat queda oculta con su resto. La única compra con cuenta lleva una clave opaca. El informe y el CSV no contienen correos, marcas de hilo ni identificadores.
- Hallazgo: la tienda local cuenta los días en UTC (`timezone_string` vacío, desfase 0). `ChatSalesSource::ledger_available()` devuelve falso en ese caso y el cuadre debe quedar `no_data`. La prueba simula la zona de producción (`America/Bogota`) solo en su proceso.

## Conexión pendiente

1. `Module.php` (reservado por el PR #423): construir `ChatSalesSource` con la resolución hilo → canal de `ThreadLinks` y una sal de `Secrets`, y `ChatOutcomesReport` con `orders`, `refunds`, una lectura de `episodes` del almacén analítico (`started_at`, `first_useful_at` como `first_reply_at`, `resolved_at`, y la clave de compradora solo si hay vínculo verificado), el libro solo si `ledger_available()`, y el horario de servicio de la configuración. Después, `ChatOutcomesController` con las mismas reglas de equipo y auditoría que `ReportsController`.
2. `RouteDescriptors`: `GET /reports/chat-outcomes` (`get`) y `GET /reports/chat-outcomes/export` (`export`).
3. Interfaz: una vista en `app/src/sections/reports/Reports.jsx` que lea estos estados, y la prueba Playwright `tests/e2e/smoke/bsc-chat-cnx05.spec.js` a 1366 × 768 y 390 × 844. No se hizo: sin ruta publicada no hay qué mostrar.
4. Pestaña en Informes BSC: `admin/bsc-reports-page.php` (reservado por el PR #428) no tiene filtro de pestañas, solo `function_exists`. Se conecta definiendo `bsc_reports_tab_chat()` y añadiendo su entrada en `bsc_get_report_tabs()` cuando ese PR se integre.

## Límites y pendientes

- El horario de servicio real, los umbrales `min_group` y `min_sample` y la ventana de atención de 30 días son decisiones del negocio. Aquí son parámetros con valores de prueba.
- La marca `_bsc_chat_thread_id` solo la ponen hoy algunos flujos, como el de talleres (ver la nota de OPS04 en `Module.php`). Sin esa marca, una venta del chat cuenta en el resto, así que con datos reales la cifra del chat puede quedar corta.
- Accesibilidad, teclado, navegación nativa y recuperación tras error en pantalla dependen de la interfaz pendiente.
- Revisión independiente pendiente antes del cierre.

## Reversión

Basta revertir el commit: son archivos nuevos, sin migraciones, opciones ni rutas registradas.
