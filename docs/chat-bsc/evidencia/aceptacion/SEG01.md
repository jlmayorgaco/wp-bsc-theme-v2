# SEG01 · Recuperar compra y recompra sin duplicar

Base `babc0a9` (rama MVP2), rama `ticket/SEG01-recuperar-sin-duplicar`. Datos inventados (`@example.invalid`), reloj controlado, sin red, sin envíos y sin credenciales.

## Punto de partida
- El correo de bolsa (`inc/abandoned-cart.php`), el aviso de Wompi (`inc/payments/wompi-reminders.php`) y la recompra o reactivación por correo (`emails/bsc-followup-emails.php`) pasan por `bsc_marketing_reminder_send()`. Con la compuerta del chat instalada, todo comparte una reserva `motivo:persona:semana` y un límite de 7 días (`ReserveContact`).
- Quedaban tres huecos: la reserva es semanal y no conoce el objeto (la misma bolsa o el mismo pedido podían volver a avisarse en otra semana), una recompra podía salir con una recuperación pendiente, y un pago o una baja solo se notaban al intentar el envío, no en lo pendiente.

## Qué cambió
- `inc/recovery-coordination.php` (nuevo): registro compartido mínimo en la opción `bsc_recovery_ledger`, **apagado de fábrica** (`bsc_recovery_coordination_enabled` = `no`). Una entrada por objeto (`cart`, `order`, `quote`, `repurchase`, `inactive`, todos HMAC con la sal del sitio) con las claves seudónimas de la persona. No guarda correos, nombres ni números de pedido.
  - `bsc_recovery_claim()` / `bsc_recovery_finish()`: un objeto se recupera una vez por cualquier canal y semana (`held` → `sent`, `released` o `reconcile`). Un envío en curso que nadie cerró pasa a conciliación a los 15 minutos y no se reenvía.
  - Una recompra o reactivación (`kind=repurchase`) devuelve `recovery_open` si la persona tiene una recuperación pendiente, en curso, en conciliación o enviada hace menos de 7 días, o una bolsa vigente en la tienda.
  - Pago verificado (`woocommerce_payment_complete`, `bsc_wompi_payment_verified`, cambio de estado) o baja (`bsc_contact_withdrawn`) → `bsc_recovery_cancel_person()`: cancela lo pendiente del registro, detiene las bolsas pendientes de la tienda (enlace anulado) y emite `bsc_recovery_followups_cancelled` para el chat. Un envío en curso que no llega a salir queda `cancelled`.
  - Bolsa recordada que se vuelve pedido (`woocommerce_checkout_order_processed`, después de ligarla): el pedido cuenta como recuperado y su pago fallido no recibe un segundo aviso.
  - Si existe la puerta única de AUT-01 (`bsc_contact_gate_facts`, PR #405), una baja vigente allí también cancela. Se usa con `function_exists`: sin ese PR no cambia nada.
- `emails/bsc-followup-emails.php`: `bsc_marketing_reminder_send()` reserva el objeto si el sujeto trae `recovery_object`. Si el registro niega, informa `aborted` a la compuerta del chat (libera su reserva semanal) y devuelve `blocked` (ya recuperado o cancelado) o `suppressed` (en curso, recuperación abierta, error). Recompra e inactividad llevan su objeto.
- `inc/abandoned-cart.php`, `inc/payments/wompi-reminders.php`: añaden el objeto al sujeto con `bsc_recovery_tag()`, que con el interruptor apagado devuelve el sujeto idéntico.
- Chat: `ReserveContact` acepta tres hechos opcionales (`object_sent` → `already_sent`, `object_busy` → `taken`, `recovery_open` → nuevo `recovery_open`). Si faltan, el resultado es el de antes. Un valor no booleano es `error`. `CommercialContactFacts` los toma de `bsc_recovery_contact_facts()` si el tema la define. `PlanReorder::from_reserve` y `RecoverCart` traducen `recovery_open` a `blocked` sin cancelar el trabajo.

## Resultados (esperado frente a observado)
| Caso | Esperado | Observado |
|---|---|---|
| Interruptor de fábrica | apagado, sujeto idéntico, envío previo igual, sin registro | cumple |
| Misma bolsa: correo, reintento, WhatsApp y otra semana | 1 envío; los demás `blocked`/`sent` | 1 envío simulado |
| Registro niega con compuerta del chat | se informa `aborted` | cumple |
| Interrupción tras reservar | otro canal espera; a los 15 min `reconcile`; el proceso tardío no cierra | cumple |
| Fallo claro y reintento | `released`; un reintento gana y queda `sent` | cumple |
| Recompra con recuperación abierta (chat agendado, enviada hace < 7 días, bolsa de la tienda) | `suppressed` / `recovery_open`, 0 envíos | cumple |
| Recompra pasada la vigencia del enlace | puede salir | cumple |
| Pago verificado (pedido desechable) | chat cancelado, bolsa detenida y sin enlace, envío en curso `cancelled`, aviso al chat; repetir no cambia nada | cumple |
| Baja por WhatsApp | cancela también el correo pendiente | cumple |
| Bolsa recordada → pedido con pago fallido | el aviso de Wompi responde `sent`; el chat ve `object_sent` | cumple |
| 5 procesos PHP concurrentes sobre el mismo pedido | 1 ganador | `{"taken":4,"won":1}` |
| Rastro | agregado, sin correos ni claves | `{"recovery.cancelled":3,"recovery.reconcile":1,"recovery.sent":5,"repurchase.cancelled":1}` |
| Apagar y volver a encender | sin efecto apagado; las claves se conservan | cumple |
| Chat: pedido recuperado por correo, en curso, recompra con recuperación abierta, carrera durante la reserva, evidencia inválida, registro caído | `already_sent`, `taken`, `recovery_open`, reserva liberada, `error`, `error` | 20 de 20 |

## Comandos
- `BSC_LOCAL_INTEGRATION=1 php tests/recovery-coordination-integration.php` (WordPress local con este tema) → 38 comprobaciones, limpieza correcta. Repetida desde estado limpio con el mismo resultado.
- `bash tools/chat-test.sh SEG01` → 1 de 1 (20 comprobaciones).
- Regresión: `bash tools/chat-test.sh OUT99 OUT03 OUT04 OUT07 MKT10 CON01` → 6 de 6. `MKT02` falla igual en la base `babc0a9` sin estos cambios (preexistente, ajeno).
- Tema: `tests/cart-recovery.php` (64), `tests/wompi-reconciliation.php` (196), `tests/order-recovery-claim.php` (32), `tests/recovery-simulation.php`; integración `cart-recovery`, `recovery-quote`, `sale-recovery`, `guest-order-recovery`: todo pasa.
- `php -l` en cada PHP tocado, `git diff --check`, `node docs/chat-bsc/plan/tablero.cjs check`.

## Límites sin verificar
- **Cableado del chat en `Module.php`.** `Module.php` tiene PRs abiertos (#409, #411, #413) y no se tocó. Por eso el chat **lee** el registro, pero no **escribe** en él: no registra sus seguimientos agendados (`bsc_recovery_open`) ni sus envíos (`bsc_recovery_claim`/`finish` con `source=chat`), y no escucha `bsc_recovery_followups_cancelled` para cancelar su agenda de inmediato. Lo que el chat envía lo sigue viendo la tienda a través de la compuerta compartida (`bsc_cart_reminder_allowed`, ventana de 7 días). Su agenda se cancela al revisarla antes de enviar (compra, baja), no en el momento del pago.
- La baja del chat (`WithdrawConsent`) no emite todavía `bsc_contact_withdrawn`. Hace falta conectarla en `Module.php`.
- El pedido de origen que entrega `RecoverySource` para un intento fallido no se comprobó con la implementación real (solo hay dobles). El hecho `object_sent` depende de que llegue `origin_order_id`.
- Recompra parcial por variante y aviso voluntario de agotados (otros criterios de la ficha) no se tocaron: dependen de `PlanReorder`/`ReplenishmentClock` y de #380.
- No se probó con tráfico real, MySQL de producción ni la compuerta real del chat. La prueba concurrente usa procesos locales y `GET_LOCK`.

## Reversión
Dejar `bsc_recovery_coordination_enabled` en `no` (valor de fábrica): todo vuelve al comportamiento anterior y la opción `bsc_recovery_ledger` se conserva con sus claves de deduplicación. Para retirar el código: quitar el `require` de `functions.php`, borrar `inc/recovery-coordination.php` y las llamadas a `bsc_recovery_tag()`/`bsc_recovery_claim()` (todas protegidas con `function_exists`), y revertir las constantes y casos `recovery_open` del chat (los hechos son opcionales, así que el resto del chat no depende de ellos).
