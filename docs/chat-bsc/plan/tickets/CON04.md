# CON04 · Pago, guía, entrega y pedido conectados

P3 · Integración · ola 17 · revisión especializada · trabajo local · hito H5

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de CON04 acredita su alcance original. Para continuar «Pago, guía, entrega y pedido conectados» revisar [VENTA07](VENTA07.md) (Verificar identidad y pedido exacto), [ENV01](ENV01.md) (Preparar despacho y conciliar guía). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Sesión 7 pide 5678. Nunca responder por 1234 aunque sea la última compra de la misma cuenta.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Conectar la posventa:

- `OnPaid` (SALE05) en `bsc_wompi_payment_verified` (prioridad 20) y `sweep` en `periodic()`; el tema escribe `_bsc_wompi_approved_cents` junto a `_bsc_wompi_approved_id`.
- `OnTracking` (POS01) en `bsc_order_tracking_saved` y `sweep`; `bsc_chat_tracking_activated_at` al encender.
- POS02 (`AskAboutDelivery`, `RecordDeliveryReply`, `OpenIssue`) con `sweep` y respuesta por texto o botón antes del bot; opción `bsc_chat_delivery_transit_days` editable en Ajustes.
- NEG03: migración y adaptador `address_requests`, `ChangeAddress`/`ResendPayLink`, oyente de `bsc_address_change_validated`, `purge()`; exportación y borrado OPS02.
- OUT03: `reconcile_stale` en el watchdog; el filtro del correo sigue sin engancharse sin adaptador `ContactFacts`.
- Migraciones pendientes (`thread_links`, `link_attempts`, `special_orders`) y sus purgas.

Prioridad vigente: [ROADMAP §2.1](../ROADMAP.md). Inventario de conexión pendiente en las evidencias de las fichas de entrada.

## Entradas

- [CON03](CON03.md)
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Module.php`
- `inc/payments/wompi-security.php`
- `plugins/bsc-chat/src/Infrastructure/Store/AddressRequests.php`
- `plugins/bsc-chat/migrations/018_postsale.php`
- `plugins/bsc-chat/src/Infrastructure/Store/ThreadLinks.php`
- `plugins/bsc-chat/src/Application/Assistant/ProcessTurn.php`
- `plugins/bsc-chat/src/Infrastructure/Store/Delivery.php`
- `plugins/bsc-chat/src/Infrastructure/Store/Tracking.php`
- `plugins/bsc-chat/src/Infrastructure/Db/PrivacyStore.php`
- `plugins/bsc-chat/tests/integration/NEG03.php`
- `plugins/bsc-chat/tests/integration/CON04.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] En Local (pago simulado con el evento de Wompi de pruebas): el pago confirma una vez y avisa a la clienta, guardar la guía la avisa, la pregunta de entrega llega con plazo configurado, y la clienta verificada consulta su pedido desde el chat.
- [ ] Con el chat apagado, Wompi, pedidos y correos se comportan como hoy (prueba de paridad).
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

Suite del ticket y suite completa, PHPCS, `npm run lint`. Evidencia en `docs/chat-bsc/evidencia/CON04.md`.
