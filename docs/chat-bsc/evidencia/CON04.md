# CON04 · Pago, guía, entrega y pedido conectados

Estado: construido y probado en Local (simulación, sin Wompi real, correos bloqueados). Sin commit ni push.

## Qué queda conectado

Todo cuelga de una bandera apagada por defecto, `BSC_CHAT_POSTSALE` (como `BSC_CHAT_CHECKOUT_LINK`). Apagada, o con el módulo apagado, no se registra ningún gancho del tema, no corre ningún barrido y el asistente trata a toda visitante como no verificada.

| Pieza | Conexión |
|---|---|
| `OnPaid` (SALE05) | `bsc_wompi_payment_verified` prioridad 20, y `sweep(50)` en `periodic()` |
| `OnTracking` (POS01) | `bsc_order_tracking_saved` y `sweep()` en `periodic()`; `bsc_chat_tracking_activated_at` se guarda la primera vez que la bandera está encendida |
| `AskAboutDelivery` (POS02) | `sweep()` en `periodic()`; solo canal web |
| `RecordDeliveryReply` (POS02) | `ProcessTurn` recibe `after_sales`: después de `EscapeHatch`, antes de la venta y nunca con texto inyectado. «1/2/3» o texto libre; lo que no se entiende pasa a una asesora (así lo define POS02) |
| `ChangeAddress` / `ResendPayLink` (NEG03) | construidos; `purge()` corre siempre; `bsc_address_change_validated` resuelve la solicitud. **No hay disparador de chat** que los llame (ver límites) |
| `LinkThreads::recognise` (CX04) | adaptador `ThreadLinks` + `PageContext`; alimenta las herramientas de pedidos y de puntos |
| `ReserveContact::reconcile_stale(900)` (OUT03) | en `periodic()`, con `ContactFacts` que falla cerrado; el filtro del correo del tema **no** se engancha |
| Migración `018_postsale.php` | `address_requests`, `thread_links`, `link_attempts`, `special_orders`. `special_orders` solo tiene tabla (sin adaptador) |
| Cifrado | `ENCRYPTED_COLUMNS` suma `address_requests.cipher` y `special_orders.cipher` (ADM20 pasa) |
| Retención | `ChangeAddress::purge()` y `LinkThreads::purge()` corren aunque la bandera esté apagada |
| OPS02 | **borrado** de `address_requests`, `special_orders` y `thread_links` en `PrivacyStore::erase()`. La **exportación** de las tablas nuevas no se hizo (el paginado es complejo); `AddressRequests::export()` existe pero no está enlazado |

## Archivos

Nuevos: `plugins/bsc-chat/migrations/018_postsale.php`, `src/Infrastructure/Store/AddressRequests.php`, `src/Infrastructure/Store/ThreadLinks.php`, `tests/integration/CON04.php`, `docs/chat-bsc/evidencia/CON04-capturas/`.

Modificados (los marcados * están fuera de la lista del ticket):
- `src/Module.php`: imports, `$turn_thread`, `postsale_on()`, `connect_postsale()`, tres manejadores públicos de ganchos, fábricas de servicios, pasos de `periodic()`, `page_context()` (extraído de `web_cart_controller`), `turn_customer()`, `ENCRYPTED_COLUMNS`. PHPCS: 36 errores, los mismos que en HEAD.
- `src/Application/Assistant/ProcessTurn.php` *: último parámetro `?callable $after_sales`.
- `src/Infrastructure/Store/Delivery.php` *: `asked_order(thread)`.
- `src/Infrastructure/Store/Tracking.php` *: ver hallazgo 1.
- `src/Infrastructure/Db/PrivacyStore.php` *: borrado OPS02 de las tablas nuevas.
- `inc/payments/wompi-security.php` * (tema): guarda `_bsc_wompi_approved_cents` junto a `_bsc_wompi_approved_id`.
- `tests/integration/NEG03.php` *: la prueba de «ninguna marca extra tras un cobro aprobado» ahora admite `_bsc_wompi_approved_cents` y comprueba su valor.
- `wp-content/mu-plugins/bsc-chat-local.php` * (fuera del repo): `BSC_CHAT_POSTSALE => '1'` y, en `init`, la opción `bsc_chat_delivery_transit_days` (solo si no existe).

## Hallazgos

1. **Bug real de POS01 con HPOS.** Pedidos BSC guarda la guía y las marcas del correo con `update_post_meta`. Con HPOS activo y la sincronía apagada (así está Local) eso no llega a `$order->get_meta()`, y `Store\Tracking` no veía la guía: el aviso nunca salía. Arreglo mínimo: `Tracking::theme_meta()` lee la marca del pedido y, si está vacía, `get_post_meta`. Las pruebas de POS01 no lo detectaban porque simulan el pedido.
2. **El widget real no envía el login.** Usa `credentials:'omit'` y nunca llama a `/web/context`, así que `customer_signed_in` no puede ser verdadero desde el widget enviado. El reconocimiento queda diseñado sobre la ruta de WEB03 y funciona (ver prueba), pero falta un seguimiento en `widget.js`, `Widget.php` y el controlador web para que el widget la llame. En la demo, el guion hace lo que el widget debería: pide el nonce REST con la cookie de la clienta y llama a `POST /web/context`.
3. Plazos de tránsito por **transportadora**, no por ciudad: el callback de `AskAboutDelivery` solo recibe la clave de transportadora. La demo usa 3 días para Servientrega y 5 para el resto; el 3/5 Bogotá/resto del plan no es expresable sin cambiar `AskAboutDelivery`.
4. Un duplicado de `update_post_meta('_bsc_tracking_saved_at')` en `admin/bsc-orders-page.php` (líneas ~784-788) existe desde antes; no lo toqué.
5. `ThreadLinks::audit` guarda solo la acción: `AuditStore::append` exige un `ref_id` con forma de UUID.

## Pruebas

- `bash tools/chat-test.sh CON04 CON03 SALE05 POS01 POS02 NEG03 OUT03 ADM20 CX04 OPS02` → **10 de 10**.
- Suite completa (`NODE_PATH=<tema>/node_modules`): **113 de 115**. Fallan `APP01` y `APP02` solo porque el compilado de `plugins/bsc-chat/assets/app` no coincide con `app/src`; es el trabajo en curso de APP06, ajeno a este ticket.
- `CON04.php`: migración aceptada por el descubridor; apagado por defecto (ganchos, barridos, `turn_customer`, `after_sales`); orden del turno; prioridad 20; cifrado declarado; `AddressRequests` contra MySQL desechable (creada, duplicada, actualizada, pedido ajeno rechazado, dirección cifrada en la base, lectura descifrada, retención, resolución una sola vez, exportación y borrado).
- `--php -l` sin errores en todos los PHP tocados. PHPCS: archivos nuevos con 1 error de `@throws` ya corregido y advertencias menores de alineación y `json_encode`.
- La paridad con el chat apagado se prueba de forma estática (el código de conexión no corre sin la bandera). No hay prueba en vivo con la bandera apagada.

## Prueba en https://bsc.local

Guion: `docs/chat-bsc/evidencia/CON04-capturas/con04-demo.cjs` (log en `con04-demo.log.txt`). Usa `scenario.php` y `wp.php` del scratchpad de la sesión: crean la clienta y el producto, el pedido ligado al hilo, y simulan el evento de Wompi.

Pasos de la última ejecución (pedido #69669, hilo `6f3fa794-1743-4d84-b1ee-f79392befe9a`):
1. La clienta (con sesión iniciada) abre el widget en el producto y saluda; el guion llama a `/web/context` con cookie y nonce → 200.
2. Pago: se llama a `bsc_wompi_reconcile_transaction` con una transacción sintética `APPROVED` (sin llamar a Wompi), dos veces. Resultado: un solo aviso visible, `_bsc_wompi_approved_cents=6000000`. Captura `01-pago-confirmado.png`.
3. Guía: se guarda desde Pedidos BSC por el AJAX real `bsc_save_tracking` con la cookie de administradora, con enlace de Servientrega. El aviso llega. `02-guia.png`.
4. Entrega: barrido con el reloj adelantado 4 días → pregunta con las tres opciones. `03-pregunta-entrega.png`. La clienta responde «1» → «Dejamos anotado que tu pedido #69669 está en tus manos». `04-entrega-confirmada.png`.
5. «¿Dónde está mi pedido?» → estado de los pedidos de la clienta verificada (tres pedidos, con su guía y estado de entrega). `05-estado-pedido.png`.
6. Errores de página: ninguno.

Para esta prueba el hilo estaba en estado `bot`, que es como lo deja el flujo de pedido; `OnPaid` solo escribe a la clienta si no hay asesora. La carga de ese estado la hace el guion `scenario.php` (no hubo ajuste manual en la base en la ejecución final).

## Datos creados en Local (todos de prueba)

- Usuaria `con04-clienta` (id 92, `con04-clienta@example.invalid`, rol customer). Su bienvenida fue descartada por el mu-plugin.
- Producto `CON04 Producto de prueba` (id 69666, SKU `CON04-PRUEBA`, 50.000 COP, stock 20).
- Pedidos #69667, #69668 y #69669 (ligados cada uno a su hilo, pagados con la transacción sintética `con04-tx-<pedido>`; #69668 y #69669 con guía y entrega preguntada, #69669 con entrega confirmada). Efectos del pago real en WooCommerce: `payment_complete`, descuento de stock y puntos Bubble sobre la clienta de prueba. Con la guía guardada, el estado de #69668 y #69669 pasó a `shipped`.
- Tres hilos web y sus cotizaciones y eventos en las tablas del chat.
- Opciones: `bsc_chat_tracking_activated_at` (fijada al encender la bandera) y `bsc_chat_delivery_transit_days`.
- Migración 018 aplicada con `Module::install()`.
- Cookies temporales y estado en el scratchpad de la sesión (`scratchpad/con04/`), fuera del repo.

## Límites y pendiente

- Sin disparador de chat para `ChangeAddress` y `ResendPayLink`: existen y se prueban en NEG03, pero no hay una ruta del turno que los llame.
- No se escribió `tests/e2e/smoke/bsc-chat-con04.spec.js` (la tarea no lo pidió); lo cubre el guion de Playwright con su log.
- OPS02: falta la exportación de las tablas nuevas.
- Widget sin login (hallazgo 2) y WhatsApp sin ventana ni consentimiento para la pregunta de entrega (`allows` solo acepta web).
- `ContinueOnWhatsApp` se construyó con cierres que no hacen nada y apagado: el código de WhatsApp sigue sin conectarse.
- `OnTracking` envía sin asesora solo en simulación con la autonomía «drafted»; en producción queda como borrador interno hasta decidir la autonomía.

## Integración del coordinador

**Verificación.** Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente.

**Ficha ampliada** con estos archivos:
- `ThreadLinks`
- `ProcessTurn`
- `Delivery`
- `Tracking` (incluye el arreglo de HPOS)
- `PrivacyStore`
- la prueba de NEG03

La prueba e2e quedó cubierta por el guion de demostración.

**Pendiente para el MVP**, en una ficha de cierre:
- El widget no envía la sesión, así que una clienta con login no queda verificada.
- `GET /products` responde 403.
- La bolsa no se muestra en solo lectura antes de tomar el chat.
- `ChangeAddress` y `ResendPayLink` no se llaman desde el turno.
- La spec de APP01 dice «No encontramos esta sección».

**Antes de producción**
- Revisión especializada del cambio en `wompi-security.php` (`_bsc_wompi_approved_cents`) y de la lectura de respaldo HPOS.
- Plazos de entrega por transportadora definidos por Operaciones.
